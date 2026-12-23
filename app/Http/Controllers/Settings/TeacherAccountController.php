<?php

namespace App\Http\Controllers\Settings;

use App\Concerns\ProfileValidationRules;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ViewTeacher;
use App\Models\User;
use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\Exception\AwsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RSL\LaravelCognito\Services\Settings;

class TeacherAccountController extends Controller
{
    use ProfileValidationRules;

    private const EXIT_REASONS = [
        'fully_booked', 'stopped_teaching', 'too_few_enquiries', 'unsuitable_enquiries',
        'hard_to_use', 'alternative', 'privacy', 'duplicate', 'cost', 'billing',
        'technical', 'support', 'inactive', 'other',
    ];

    public function show(Request $request): JsonResponse
    {
        return response()->json($request->user()->only('name', 'email', 'first_name', 'last_name'))->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, string $action, Settings $settings, CognitoIdentityProviderClient $client): JsonResponse
    {
        $user = $request->user();
        abort_if($action === 'delete' && $user->can('view-dashboard'), 403);
        $proof = $request->session()->get('cognito.authenticated');
        $subject = $proof['subject'] ?? '';
        $delegated = $request->attributes->has('teacherView');
        if ($delegated) {
            $actor = $request->user(config('cognito.guard'));
            abort_unless($actor->can('view-dashboard') && $actor->id !== $user->id
                && in_array($action, ['name', 'delete'], true), 403);
            if ($action === 'delete') {
                abort_unless($request->input('teacher_id') === $user->id, 409, 'Check the teacher account and try again.');
            }
        } else {
            abort_unless($subject && ($proof['issuer'] ?? '') === $settings->issuer()
                && DB::table('cognito_identities')->where(['user_id' => $user->id, 'subject' => $subject, 'issuer' => $proof['issuer']])->exists(), 403);
        }

        $rules = match ($action) {
            'name' => [
                'first_name' => ['required', 'string', 'max:127', 'regex:/\p{L}/u'],
                'last_name' => ['required', 'string', 'max:127', 'regex:/\p{L}/u'],
            ],
            'email' => ['email' => $this->emailRules($user->id)],
            'verify-email' => ['code' => ['required', 'string', 'max:64']],
            'password' => ['password' => ['required', 'string', 'confirmed', 'max:256', 'different:current_password']],
            'delete' => [
                'confirmation' => ['required', 'in:DELETE'],
                'reasons' => ['required', 'array', 'list', 'min:1', 'max:'.count(self::EXIT_REASONS)],
                'reasons.*' => ['required', 'string', 'distinct', Rule::in(self::EXIT_REASONS)],
            ],
        };
        if ($action === 'email' && is_string($request->email)) {
            $request->merge(['email' => strtolower(trim($request->email))]);
        }
        if (in_array($action, ['email', 'password'], true)) {
            $rules['current_password'] = ['required', 'string', 'max:256'];
        }
        $data = $request->validate($rules);

        if ($action === 'name') {
            $user->first_name = $data['first_name'];
            $user->last_name = $data['last_name'];
            $user->name = $user->first_name.' '.$user->last_name;
            $user->has_local_name = true;
            $user->save();

            return $this->show($request);
        }

        if ($action === 'delete') {
            if (! $delegated) {
                Auth::logout();
            }
            DB::transaction(function () use ($user, $data) {
                $target = User::lockForUpdate()->findOrFail($user->id);
                abort_if($target->can('view-dashboard'), 403);
                $target->delete();
                // Keep only aggregate counts, with no account identifiers or free text.
                sort($data['reasons']);
                foreach ($data['reasons'] as $reason) {
                    $counts = DB::table('account_exit_counts');
                    $counts->insertOrIgnore(['reason' => $reason]);
                    $counts->where('reason', $reason)->increment('total');
                }
            });
            if ($delegated) {
                ViewTeacher::stop($request);

                return response()->json(['deleted' => true, 'returnToAdmin' => true]);
            }
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['deleted' => true]);
        }

        try {
            if ($action === 'verify-email') {
                $pending = $request->session()->get('teacher.email_change');
                if (($pending['subject'] ?? null) !== $subject || $pending['expires'] < time()) {
                    return response()->json(['message' => 'Request a new email code to continue.'], 422);
                }
                $token = Crypt::decryptString($pending['token']);
                $client->verifyUserAttribute(['AccessToken' => $token, 'AttributeName' => 'email', 'Code' => $data['code']]);
                $attributes = $this->attributes($client, $token, $subject);
                abort_unless(($attributes['email_verified'] ?? '') === 'true' && ($attributes['email'] ?? '') === $pending['email'], 409);
                $user->email = $pending['email'];
                $user->email_verified_at = now();
                $user->save();
                $request->session()->forget('teacher.email_change');

                return $this->show($request);
            }

            $login = ['USERNAME' => $user->email, 'PASSWORD' => $data['current_password']];
            if ($secret = $settings->get('client_secret')) {
                $login['SECRET_HASH'] = base64_encode(hash_hmac('sha256', $user->email.$settings->clientId(), $secret, true));
            }
            $result = $client->initiateAuth(['AuthFlow' => 'USER_PASSWORD_AUTH', 'ClientId' => $settings->clientId(), 'AuthParameters' => $login]);
            $token = $result['AuthenticationResult']['AccessToken'] ?? null;
            if (! $token) {
                return response()->json(['message' => 'Your sign-in requires an additional challenge. Contact support for help.'], 403);
            }
            $this->attributes($client, $token, $subject);

            if ($action === 'password') {
                $client->changePassword(['AccessToken' => $token, 'PreviousPassword' => $data['current_password'], 'ProposedPassword' => $data['password']]);
                $request->session()->forget('teacher.email_change');

                return response()->json(['changed' => true]);
            }

            $client->updateUserAttributes(['AccessToken' => $token, 'UserAttributes' => [['Name' => 'email', 'Value' => $data['email']]]]);
            $request->session()->put('teacher.email_change', [
                'subject' => $subject, 'email' => $data['email'], 'token' => Crypt::encryptString($token), 'expires' => time() + 900,
            ]);

            return response()->json(['verificationRequired' => true]);
        } catch (AwsException $e) {
            $message = match ($e->getAwsErrorCode()) {
                'NotAuthorizedException', 'UserNotFoundException' => 'Check your current password or sign in again.',
                'InvalidPasswordException', 'PasswordHistoryPolicyViolationException' => 'Choose a different password that meets the password requirements.',
                'AliasExistsException' => 'That email address is already in use.',
                'CodeMismatchException', 'ExpiredCodeException' => 'Check your code or request a new one.',
                'TooManyRequestsException', 'LimitExceededException' => 'Please wait before trying again.',
                default => 'The sign-in service could not complete this change. Please contact support.',
            };

            throw ValidationException::withMessages(['account' => $message]);
        }
    }

    private function attributes(CognitoIdentityProviderClient $client, #[\SensitiveParameter] string $token, string $subject): array
    {
        $attributes = array_column($client->getUser(['AccessToken' => $token])['UserAttributes'], 'Value', 'Name');
        abort_unless(($attributes['sub'] ?? null) === $subject, 403);

        return $attributes;
    }
}
