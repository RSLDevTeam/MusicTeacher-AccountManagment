<?php

namespace App\Http\Controllers;

use App\Services\Turnaround;
use App\Services\TeacherProfileMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class TeacherProfilePilotController extends Controller
{
    // One of the six slots is reserved for the portrait. The cover comes from the gallery.
    private const MAX_GALLERY_PHOTOS = 5;

    // Lesson price currencies offered by the profile editor (Stripe presentment).
    private const LESSON_CURRENCIES = [
        'GBP', 'EUR', 'USD', 'AUD', 'CAD', 'NZD', 'AED', 'BRL', 'CHF', 'CZK', 'DKK', 'HKD',
        'HUF', 'IDR', 'ILS', 'INR', 'JPY', 'KRW', 'MXN', 'MYR', 'NOK', 'PHP', 'PLN', 'RON', 'SEK', 'SGD', 'THB', 'ZAR',
    ];

    private const CHOICES = [
        'levels_taught' => [
            "Beginner (up to Grade 5)",
            "Intermediate (Grades 5-8)",
            "Advanced (Grade 8 and above)",
            "Professional Musicians/Teachers",
        ],
        'class_sizes' => [
            "One-to-One (Individual)",
            "Duo (Two students)",
            "Trio (Three students)",
            "Group (Four students+)",
        ],
        'exam_boards' => [
            "I don't teach grades to my students",
            "ABRSM (Associated Board of the Royal Schools of Music)",
            "AMEB (Australian Music Examinations Board)",
            "London Academy of Music & Dramatic Art (LAMDA)",
            "London College of Music",
            "MTAC (Music Teachers' Association of California)",
            "Music Teachers’ Board (MTB Exams)",
            "RCM (Royal College of Music)",
            "RGT@LCM",
            "Royal Conservatory of Music (Canada)",
            "RSL Awards (Rockschool)",
            "Suzuki Graduations",
            "Trinity College London",
            "Trinity Rock & Pop",
        ],
        'lesson_frequency' => [
            "Daily",
            "Weekly",
            "Fortnightly",
            "Monthly",
            "Flexible Schedule",
        ],
        'payment_plans' => [
            "Pay-As-You-Go",
            "Block Bookings",
            "Fortnightly",
            "Monthly",
            "Termly",
            "Lesson Vouchers",
        ],
        'payment_methods' => [
            "Cash",
            "Check / Cheque",
            "Online Bank Transfer",
            "PayPal",
            "Contactless",
            "Google Pay",
            "Apple Pay",
            "Samsung Pay",
            "Stripe",
            "Venmo",
            "Zelle",
            "Square",
        ],
    ];

    public function __construct(private TeacherProfileMedia $media) {}

    public function edit(Request $request): JsonResponse
    {
        $profile = $this->profile($request);
        $draft = json_decode($profile->draft ?? '{}', true);
        // Keep the editor's ISO display convention while storing Stripe API codes.
        if (isset($draft['currency'])) {
            $draft['currency'] = strtoupper($draft['currency']);
        }
        $review = DB::table('teacher_profile_reviews')->where('profile_id', $profile->id)->latest('id')
            ->first(['id', 'status', 'feedback']);

        return response()->json([
            'draft' => collect($draft)->except(['photo', 'gallery_paths'])->all(),
            'review' => ($this->complete($draft) || $review?->status === 'changes_requested') ? $review : null,
            'hasPhoto' => isset($draft['photo']),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request): JsonResponse
    {
        $profile = $this->profile($request);
        $status = DB::transaction(function () use ($request, $profile): string {
            $current = DB::table('imported_teacher_profiles')->lockForUpdate()->find($profile->id);
            abort_unless($current && (int) $current->user_id === $request->user()->id, 404);
            $previous = json_decode($current->draft ?? '{}', true);
            $guided = $request->has('review_id');
            if ($guided) {
                $request->validate(['review_id' => ['required', 'integer', 'min:1']]);
                $review = DB::table('teacher_profile_reviews')->where('profile_id', $current->id)
                    ->latest('id')->lockForUpdate()->first(['id', 'status', 'feedback']);
                abort_unless($review?->id === $request->integer('review_id') && $review->status === 'changes_requested',
                    409, 'Your profile has changed. Reload to see its latest status.');

                // Reuse the normal profile validation without copying untouched fields from the browser.
                $request->mergeIfMissing(['currency' => strtoupper($previous['currency'] ?? '')] + array_intersect_key($previous, array_flip([
                    'bio', 'instruments', 'terms_accepted', 'formats', 'location', 'latitude', 'longitude', 'prices',
                ])));
                if ($request->hasFile('photo_file')) {
                    $photos = $previous['photos'] ?? ['gallery' => [], 'cover' => null];
                    $photos['portrait'] = $request->input('portrait_tags', []);
                    $request->merge(['photos' => $photos]);
                }
                if (str_contains($review->feedback ?? '', 'profile image') && ! $request->hasFile('photo_file')) {
                    throw ValidationException::withMessages(['photo_file' => 'Choose a replacement profile photo.']);
                }
            }
            $required = static fn (string $key) => filled($previous[$key] ?? null) ? 'required' : 'nullable';
            $input = $request->input('instruments');
            $instruments = is_string($input) ? array_unique(array_filter(array_map('trim', explode(',', $input)))) : [];
            if (count($instruments) > 1) {
                $instruments[] = 'Multiple Instruments';
            }
            $formats = $request->input('formats');
            $inPerson = is_array($formats) && collect($formats)->contains(fn ($format) => in_array($format, ['teacher_venue', 'student_home'], true));
            $geo = $inPerson ? 'required' : 'nullable';
            $choiceRules = [];
            foreach (self::CHOICES as $key => $items) {
                $keepSelection = in_array($key, ['levels_taught', 'class_sizes', 'lesson_frequency', 'payment_plans', 'payment_methods'], true)
                    && ! empty($previous[$key]);
                $choiceRules[$key] = ['sometimes', $keepSelection ? 'required' : 'nullable', 'array', 'list', 'max:'.count($items)];
                $choiceRules[$key.'.*'] = ['string', 'distinct', Rule::in($items)];
            }
            if (is_string($request->input('photos'))) {
                $request->merge(['photos' => json_decode($request->input('photos'), true)]);
            }
            $tag = ['string', Rule::in(array_filter($instruments, fn ($name) => $name !== 'Multiple Instruments'))];
            $data = $request->validate([
                ...$choiceRules,
                'cancellation_policy' => ['sometimes', 'nullable', 'string', 'max:10000'],
                'bio' => [$required('bio'), 'string', 'min:2', 'max:10000'],
                'youngest_age' => ['sometimes', 'nullable', 'integer', 'between:1,21'],
                'instruments' => [$required('instruments'), 'string', 'max:2000', 'regex:/[^,\s]/u'],
                'primary_instrument' => ['nullable', 'string', Rule::in($instruments)],
                'terms_accepted' => ['accepted'],
                'pilot_acknowledgement' => [isset($previous['pilot_acknowledgement']) ? 'sometimes' : 'required', 'accepted'],
                'formats' => [$required('formats'), 'array', 'list', 'max:3'],
                'formats.*' => ['string', Rule::in(['teacher_venue', 'student_home', 'online']), 'distinct'],
                'location' => [$geo, 'string', 'max:255'],
                'latitude' => [$geo, 'numeric', 'between:-90,90'],
                'longitude' => [$geo, 'numeric', 'between:-180,180'],
                'visibility' => ['sometimes', Rule::in(['show', 'fully_booked', 'hide'])],
                'currency' => [$request->filled('prices') ? 'required' : $required('currency'), Rule::in(self::LESSON_CURRENCIES)],
                'prices' => [$required('prices'), 'array', 'list', 'max:5'],
                'prices.*' => ['required', 'array:minutes,amount_minor'],
                'prices.*.minutes' => ['required', 'integer', 'distinct', Rule::in([15, 30, 45, 60, 90])],
                'prices.*.amount_minor' => ['required', 'integer', 'between:1,100000000'],
                'photos' => ['sometimes', 'array:portrait,gallery,cover,defaultPosition', 'required_array_keys:portrait,gallery'],
                'photos.portrait' => ['array', 'list'],
                'photos.portrait.*' => $tag,
                'photos.defaultPosition' => ['sometimes', 'integer', 'between:0,100'],
                'photos.cover' => ['nullable', 'uuid'],
                // Keep older galleries editable without allowing extra uploads above the limit.
                'photos.gallery' => ['array', 'list', 'max:'.max(self::MAX_GALLERY_PHOTOS, count($previous['gallery_paths'] ?? []))],
                'photos.gallery.*' => ['array:id,tags,space,position', 'required_array_keys:id,tags,space'],
                'photos.gallery.*.id' => ['required', 'uuid', 'distinct'],
                'photos.gallery.*.tags' => ['array', 'list'],
                'photos.gallery.*.tags.*' => $tag,
                'photos.gallery.*.space' => ['boolean'],
                'photos.gallery.*.position' => ['sometimes', 'integer', 'between:0,100'],
                'gallery_file' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
                'photo_file' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            ]);
            if ($guided && str_contains($review->feedback ?? '', 'appropriate handle')) {
                $data += $request->validate(['proposed_handle' => [
                    'required', 'string', 'min:3', 'max:30', 'regex:/^[a-z]+(-[a-z]+)*$/D',
                    Rule::unique('imported_teacher_profiles', 'slug'), Rule::unique('admin_profiles', 'handle'),
                ]]);
            }
            $boards = $data['exam_boards'] ?? [];
            if (count($boards) > 1 && in_array(self::CHOICES['exam_boards'][0], $boards, true)) {
                throw ValidationException::withMessages(['exam_boards' => 'Choose exam boards or indicate that you do not teach grades.']);
            }
            $this->validateText($data);
            unset($data['photo_file'], $data['gallery_file']);
            if (isset($data['photos'])) {
                $ids = array_column($data['photos']['gallery'], 'id');
                $paths = array_intersect_key($previous['gallery_paths'] ?? [], array_flip($ids));
                $new = array_values(array_diff($ids, array_keys($paths)));
                if (count($new) !== (int) $request->hasFile('gallery_file')) {
                    throw ValidationException::withMessages(['photos' => 'Refresh your profile and try adding the photo again.']);
                }
                if (isset($data['photos']['cover']) && ! in_array($data['photos']['cover'], $ids, true)) {
                    throw ValidationException::withMessages(['photos' => 'Choose a cover from your photos.']);
                }
                if ($new && count($ids) > self::MAX_GALLERY_PHOTOS) {
                    throw ValidationException::withMessages(['photos' => 'Choose up to five gallery photos, including your cover. Your profile photo has its own slot.']);
                }
                if ($new) {
                    $paths[$new[0]] = $this->media->put($current->guid, $request->file('gallery_file'));
                }
                $data['gallery_paths'] = $paths;
            } elseif ($request->hasFile('gallery_file')) {
                throw ValidationException::withMessages(['photos' => 'Include the photo details.']);
            }
            if (isset($data['currency'])) {
                $data['currency'] = strtolower($data['currency']);
            }
            $data['terms_accepted'] = true;
            $data['pilot_acknowledgement'] = $previous['pilot_acknowledgement']
                ?? ['version' => 'pilot-v1', 'accepted_at' => now()->toIso8601String()];
            $draft = array_replace($previous, $data);
            unset($draft['first_name'], $draft['last_name']);
            if (! $inPerson && isset($data['formats'])) {
                unset($draft['location'], $draft['latitude'], $draft['longitude']);
            }
            $draft['account_name'] = $request->user()->name;
            if (! in_array($draft['primary_instrument'] ?? null, $instruments, true)) {
                $draft['primary_instrument'] = null;
            }
            $draft['visibility'] ??= 'show';
            if ($draft['visibility'] === 'fully_booked') {
                $draft['visibility'] = 'hide';
            }

            if ($request->hasFile('photo_file')) {
                $draft['photo'] = $this->media->put($current->guid, $request->file('photo_file'));
            }

            if ($guided && ! $this->complete($draft)) {
                throw ValidationException::withMessages(['profile' => 'Complete your profile essentials in Edit profile.']);
            }
            DB::table('imported_teacher_profiles')->where('id', $profile->id)
                ->update(['draft' => json_encode($draft, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

            // Keep snapshots immutable so a reviewer cannot approve a newer edit by mistake.
            DB::table('teacher_profile_reviews')->where('profile_id', $profile->id)->where('status', 'pending')
                ->update(['status' => 'superseded', 'updated_at' => now()]);
            if (! $this->complete($draft)) {
                return 'incomplete';
            }

            DB::table('teacher_profile_reviews')->insert([
                'profile_id' => $profile->id,
                'snapshot' => json_encode($draft, JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            return 'pending';
        });

        return response()->json(['status' => $status])->header('Cache-Control', 'private, no-store');
    }

    private function complete(array $snapshot): bool
    {
        foreach (['bio', 'photo', 'instruments', 'formats', 'currency', 'prices', 'terms_accepted'] as $key) {
            if (empty($snapshot[$key])) {
                return false;
            }
        }

        if (! in_array(strtoupper($snapshot['currency']), self::LESSON_CURRENCIES, true)) {
            return false;
        }
        if (array_diff($snapshot['formats'], ['online'])) {
            if (blank($snapshot['location'] ?? null)) {
                return false;
            }
            foreach (['latitude' => 90, 'longitude' => 180] as $key => $limit) {
                if (! is_numeric($snapshot[$key] ?? null) || abs($snapshot[$key]) > $limit) {
                    return false;
                }
            }
        }

        return $this->hasBio($snapshot['bio']);
    }

    private function hasBio(string $bio): bool
    {
        $text = html_entity_decode(strip_tags($bio), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_strlen(preg_replace('/^\s+|\s+$/u', '', $text)) >= 2;
    }

    public function photo(Request $request, ?string $image = null): HttpResponse
    {
        return $this->servePhoto(json_decode($this->profile($request)->draft ?? '{}', true), $image);
    }

    public function queue(): JsonResponse
    {
        $reviews = DB::table('teacher_profile_reviews as review')
            ->join('imported_teacher_profiles as profile', 'profile.id', '=', 'review.profile_id')
            ->whereNotIn('profile.user_id', \App\Models\User::administratorIds())
            ->where('review.status', 'pending')->orderBy('review.id')
            ->get(['review.id', 'review.snapshot', 'review.created_at', 'profile.slug'])
            ->map(function (object $review): array {
                $snapshot = json_decode($review->snapshot, true);

                return [
                    'id' => $review->id,
                    'slug' => $review->slug,
                    'submitted' => $review->created_at,
                    'complete' => $this->complete($snapshot),
                    'hasPhoto' => isset($snapshot['photo']),
                    'snapshot' => collect($snapshot)->except(['photo', 'gallery_paths'])->all(),
                ];
            })->values();

        return response()->json(['reviews' => $reviews])->header('Cache-Control', 'private, no-store');
    }

    public function reviewPhoto(int $review, ?string $image = null): HttpResponse
    {
        $submission = DB::table('teacher_profile_reviews')->find($review);
        abort_unless($submission, 404);

        return $this->servePhoto(json_decode($submission->moderated_snapshot ?? $submission->snapshot, true), $image);
    }

    private function validateText(array $data): void
    {
        foreach (['bio', 'cancellation_policy'] as $field) {
            if (! isset($data[$field])) {
                continue;
            }
            $plain = preg_replace('~</?(?:p|br|div|strong|b|em|i|u|ol|ul|li|blockquote)>~', '', $data[$field]);
            if (str_contains($plain, '<')) {
                throw ValidationException::withMessages([$field => 'Use basic text formatting only.']);
            }
        }
        if (isset($data['bio']) && ! $this->hasBio($data['bio'])) {
            throw ValidationException::withMessages(['bio' => 'Enter at least two characters.']);
        }
    }

    private function correctSnapshot(Request $request, array $snapshot): array
    {
        $gallery = array_column($snapshot['photos']['gallery'] ?? [], null, 'id');
        $instruments = array_diff(array_map('trim', explode(',', $snapshot['instruments'] ?? '')), ['Multiple Instruments', '']);
        $data = $request->validate([
            'corrections' => ['sometimes', 'array:bio,cancellation_policy,photos'],
            'corrections.bio' => ['sometimes', 'required', 'string', 'max:10000'],
            'corrections.cancellation_policy' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'corrections.photos' => ['sometimes', 'array', 'list', 'max:'.(count($gallery) + 1)],
            'corrections.photos.*' => ['array:id,tags', 'required_array_keys:id,tags'],
            'corrections.photos.*.id' => ['required', 'string', 'distinct', Rule::in(['portrait', ...array_keys($gallery)])],
            'corrections.photos.*.tags' => ['nullable', 'array', 'list', 'max:'.count($instruments)],
            'corrections.photos.*.tags.*' => ['required', 'string', Rule::in($instruments)],
        ])['corrections'] ?? [];
        $this->validateText($data);
        $changes = $data['photos'] ?? [];
        unset($data['photos']);
        if ($changes) {
            $snapshot['photos'] ??= ['portrait' => [], 'cover' => null];
            foreach ($changes as ['id' => $id, 'tags' => $tags]) {
                // Null removes the photo. An empty list keeps it without instrument tags.
                if ($id === 'portrait') {
                    if ($tags === null) {
                        unset($snapshot['photo']);
                    }
                    $snapshot['photos']['portrait'] = array_values(array_unique($tags ?? []));
                } elseif ($tags === null) {
                    unset($gallery[$id], $snapshot['gallery_paths'][$id]);
                    if (($snapshot['photos']['cover'] ?? null) === $id) {
                        $snapshot['photos']['cover'] = null;
                    }
                } else {
                    $gallery[$id]['tags'] = array_values(array_unique($tags));
                }
            }
            $snapshot['photos']['gallery'] = array_values($gallery);
        }

        return array_replace($snapshot, $data);
    }

    public function decide(Request $request, int $review): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'changes_requested'])],
            'feedback' => ['required_if:decision,changes_requested', 'nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($review, $request, $data) {
            // Take the same locks in the same order as a teacher save.
            $reviews = DB::table('teacher_profile_reviews')->where('id', $review)->where('status', 'pending');
            $profileId = (clone $reviews)->value('profile_id');
            $profile = DB::table('imported_teacher_profiles')->whereNotIn('user_id', \App\Models\User::administratorIds())
                ->lockForUpdate()->find($profileId);
            $submission = (clone $reviews)->lockForUpdate()->first();
            abort_unless($profile && $submission, 409, 'This submission is no longer pending.');
            $original = json_decode($submission->snapshot, true);
            $snapshot = $this->correctSnapshot($request, $original);
            if ($data['decision'] === 'approved' && ! $this->complete($snapshot)) {
                throw ValidationException::withMessages(['decision' => 'The teacher must complete all profile essentials first.']);
            }
            $corrected = null;
            if ($original !== $snapshot) {
                abort_unless(json_decode($profile->draft, true) == $original, 409);
                $corrected = json_encode($snapshot, JSON_THROW_ON_ERROR);
                DB::table('imported_teacher_profiles')->where('id', $profileId)
                    ->update(['draft' => $corrected, 'updated_at' => now()]);
            }
            $notes = array_filter([$data['feedback'] ?? null]);
            if (count($snapshot['photos']['gallery'] ?? []) < count($original['photos']['gallery'] ?? [])) {
                $notes[] = 'We removed teaching photos that did not meet our photo guidelines.';
            }
            if ($data['decision'] === 'approved' && ! $notes && $corrected) {
                $notes[] = 'We made small changes to your profile. You can review them below.';
            }
            Turnaround::record('profiles', $submission->created_at);
            $reviews->update([
                'moderated_snapshot' => $corrected,
                'status' => $data['decision'],
                'feedback' => $notes ? implode("\n", $notes) : null,
                'reviewer_id' => $request->user()->id,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['status' => $data['decision']])->header('Cache-Control', 'private, no-store');
    }

    private function profile(Request $request): object
    {
        abort_if($request->user()->can('view-dashboard'), 403);
        $profile = DB::table('imported_teacher_profiles')->where('user_id', $request->user()->id)->first();
        abort_unless($profile, 404);

        return $profile;
    }

    private function servePhoto(array $snapshot, ?string $image): HttpResponse
    {
        $path = $image === null ? ($snapshot['photo'] ?? null) : ($snapshot['gallery_paths'][$image] ?? null);
        abort_unless($path, 404);

        return $this->media->response($path);
    }
}
