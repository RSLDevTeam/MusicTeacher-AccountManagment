<?php

namespace App\Http\Controllers;

use App\Services\TeacherProfileMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class TeacherProfilePilotController extends Controller
{
    public function __construct(private TeacherProfileMedia $media) {}

    public function edit(Request $request): JsonResponse
    {
        $profile = $this->profile($request);
        $draft = json_decode($profile->draft ?? '{}', true);
        $review = DB::table('teacher_profile_reviews')->where('profile_id', $profile->id)->latest('id')
            ->first(['id', 'status', 'feedback']);

        return response()->json([
            'draft' => collect($draft)->except(['photo'])->all(),
            'review' => $review,
            'hasPhoto' => isset($draft['photo']),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request): JsonResponse
    {
        $profile = $this->profile($request);
        $request->mergeIfMissing(['formats' => [], 'prices' => []]);
        $required = $request->boolean('submit') ? 'required' : 'nullable';
        $geoRequired = $request->boolean('submit') && is_array($request->input('formats'))
            && collect($request->input('formats'))->contains(fn ($format) => in_array($format, ['teacher_venue', 'student_home'], true));
        $data = $request->validate([
            'first_name' => [$required, 'string', 'max:100'],
            'last_name' => [$required, 'string', 'max:100'],
            'bio' => [$required, 'string', 'max:10000'],
            'instruments' => [$required, 'string', 'max:500'],
            'formats' => [$required, 'array', 'max:3'],
            'formats.*' => ['string', Rule::in(['teacher_venue', 'student_home', 'online']), 'distinct'],
            'location' => [$geoRequired ? 'required' : 'nullable', 'string', 'max:255'],
            'latitude' => [$geoRequired ? 'required' : 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => [$geoRequired ? 'required' : 'nullable', 'numeric', 'between:-180,180'],
            'visibility' => [$required, Rule::in(['show', 'fully_booked', 'hide'])],
            'currency' => [$required, 'regex:/^[A-Z]{3}$/'],
            'prices' => [$required, 'array', 'list', 'max:20'],
            'prices.*' => ['required', 'array:minutes,amount_minor'],
            'prices.*.minutes' => ['required', 'integer', 'between:1,1440', 'distinct'],
            'prices.*.amount_minor' => ['required', 'integer', 'between:1,100000000'],
            'photo_file' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'pilot_acknowledgement' => [$request->boolean('submit') ? 'accepted' : 'nullable', 'boolean'],
        ]);
        unset($data['photo_file'], $data['pilot_acknowledgement']);

        DB::transaction(function () use ($request, $profile, $data): void {
            $current = DB::table('imported_teacher_profiles')->lockForUpdate()->find($profile->id);
            abort_unless($current && (int) $current->user_id === $request->user()->id, 404);
            $previous = json_decode($current->draft ?? '{}', true);
            $draft = array_replace($previous, $data);

            if ($request->boolean('submit')) {
                if (DB::table('teacher_profile_reviews')->where('profile_id', $profile->id)->where('status', 'pending')->exists()) {
                    throw ValidationException::withMessages(['submit' => 'A version is already in review. You can still save a draft.']);
                }
                if (! isset($draft['photo']) && ! $request->hasFile('photo_file')) {
                    throw ValidationException::withMessages(['photo_file' => 'Upload a photo of yourself before submitting.']);
                }
            }

            if ($request->hasFile('photo_file')) {
                $draft['photo'] = $this->media->put($current->guid, $request->file('photo_file'));
            }

            DB::table('imported_teacher_profiles')->where('id', $profile->id)
                ->update(['draft' => json_encode($draft, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

            if ($request->boolean('submit')) {
                $draft['pilot_acknowledgement'] = ['version' => 'pilot-v1', 'accepted_at' => now()->toIso8601String()];
                DB::table('teacher_profile_reviews')->insert([
                    'profile_id' => $profile->id,
                    'snapshot' => json_encode($draft, JSON_THROW_ON_ERROR),
                    'status' => 'pending',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return response()->json(['status' => $request->boolean('submit') ? 'pending' : 'draft_saved'])
            ->header('Cache-Control', 'private, no-store');
    }

    public function photo(Request $request): HttpResponse
    {
        return $this->servePhoto(json_decode($this->profile($request)->draft ?? '{}', true));
    }

    public function queue(): JsonResponse
    {
        $reviews = DB::table('teacher_profile_reviews as review')
            ->join('imported_teacher_profiles as profile', 'profile.id', '=', 'review.profile_id')
            ->where('review.status', 'pending')->orderBy('review.id')
            ->get(['review.id', 'review.snapshot', 'profile.slug'])
            ->map(function (object $review): array {
                $snapshot = json_decode($review->snapshot, true);

                return [
                    'id' => $review->id,
                    'slug' => $review->slug,
                    'snapshot' => collect($snapshot)->except(['photo'])->all(),
                ];
            });

        return response()->json(['reviews' => $reviews])->header('Cache-Control', 'private, no-store');
    }

    public function reviewPhoto(int $review): HttpResponse
    {
        $submission = DB::table('teacher_profile_reviews')->find($review);
        abort_unless($submission, 404);

        return $this->servePhoto(json_decode($submission->snapshot, true));
    }

    public function decide(Request $request, int $review): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'changes_requested'])],
            'checked' => ['required_if:decision,approved', 'accepted_if:decision,approved'],
            'feedback' => ['required_if:decision,changes_requested', 'nullable', 'string', 'max:2000'],
        ]);

        $updated = DB::table('teacher_profile_reviews')->where('id', $review)->where('status', 'pending')
            ->update([
                'status' => $data['decision'],
                'feedback' => $data['feedback'] ?? null,
                'reviewer_id' => $request->user()->id,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);
        abort_unless($updated, 409, 'This submission is no longer pending.');

        return response()->json(['status' => $data['decision']])->header('Cache-Control', 'private, no-store');
    }

    private function profile(Request $request): object
    {
        $profile = DB::table('imported_teacher_profiles')->where('user_id', $request->user()->id)->first();
        abort_unless($profile, 404);

        return $profile;
    }

    private function servePhoto(array $snapshot): HttpResponse
    {
        abort_unless(isset($snapshot['photo']), 404);

        return $this->media->response($snapshot['photo']);
    }
}
