<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:72'],
        ]);
        $credentials['email'] = Str::lower($credentials['email']);

        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages(['email' => 'Email or password is incorrect.']);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('memories.index'));
    }

    public function showInvitation(string $token)
    {
        $invitation = $this->invitation($token)->first();
        abort_unless($invitation && ! User::where('email', $invitation->email)->exists(), 404);

        return view('invitation', ['email' => $invitation->email, 'token' => $token]);
    }

    public function redeem(Request $request, string $token)
    {
        $account = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => $this->passwordRules(),
        ]);

        $user = DB::transaction(function () use ($token, $account) {
            $invitation = $this->invitation($token)->lockForUpdate()->first();
            abort_unless($invitation && ! User::where('email', $invitation->email)->exists(), 404);

            $user = User::create($account + ['email' => $invitation->email]);
            DB::table('invitations')->where('id', $invitation->id)->delete();

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('memories.index');
    }

    public function profile(Request $request): View
    {
        return view('profile', ['user' => $request->user()]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();
        $email = $request->input('email');
        $emailUnchanged = is_string($email) && Str::lower($email) === Str::lower($user->email);
        if (is_string($email)) {
            $request->merge(['email' => $emailUnchanged ? $user->email : Str::lower($email)]);
        }
        $profile = $request->validate([
            'name' => ['required', 'string', 'max:255', 'not_regex:/\x00/'],
            'email' => ['bail', 'required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user)],
            'current_password' => [Rule::excludeIf($emailUnchanged), 'bail', 'required', 'string', 'max:72', 'not_regex:/\x00/', 'current_password'],
        ]);

        $user->fill(['name' => $profile['name'], 'email' => $profile['email']]);
        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }
        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
        }

        return redirect()->route('profile.show')->with('status', 'Profile updated.');
    }

    public function showPasswordForm(): View
    {
        return view('profile-password');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $passwords = $request->validate([
            'current_password' => ['bail', 'required', 'string', 'max:72', 'not_regex:/\x00/', 'current_password'],
            'password' => $this->passwordRules(),
        ]);

        $user = $request->user();
        $user->password = $passwords['password'];
        $user->setRememberToken(Str::random(60));
        $user->save();
        $request->session()->regenerate(true);

        return redirect()->route('profile.show')->with('status', 'Password updated.');
    }

    public function usage(Request $request): View
    {
        $calls = DB::table('inference_calls')
            ->where('user_id', $request->user()->id)
            ->whereNotNull('actual');
        $activityCategory = "case
            when purpose in ('answer', 'intent') then 'questions'
            when purpose in ('screen', 'embed', 'rebuild') then 'indexing'
            else 'other' end";
        $activity = (clone $calls)
            ->selectRaw("$activityCategory as category, count(*) as calls, sum(actual) as cost")
            ->groupBy('category')
            ->get()->keyBy('category');

        $today = now('UTC')->startOfDay();
        $firstDay = $today->copy()->subDays(29);
        $weeklyCosts = (clone $calls)
            ->where('created_at', '>=', $firstDay->toIso8601String())
            ->where('created_at', '<', $today->copy()->addDay()->toIso8601String())
            ->selectRaw("date_trunc('week', created_at at time zone 'UTC')::date as week, $activityCategory as category, sum(actual) as cost")
            ->groupBy('week', 'category')
            ->get()->groupBy('week');

        $weeks = [];
        $firstWeek = $firstDay->copy()->startOfWeek(Carbon::MONDAY);
        for ($week = $today->copy()->startOfWeek(Carbon::MONDAY); $week->gte($firstWeek); $week->subWeek()) {
            $costs = $weeklyCosts->get($week->toDateString(), collect());
            $weeks[] = [
                'from' => $week->max($firstDay)->format('M j'),
                'to' => $week->copy()->addDays(6)->min($today)->format('M j'),
                'costs' => $costs->pluck('cost', 'category'),
            ];
        }

        $recentCalls = $calls->orderByDesc('created_at')->orderByDesc('id')->limit(10)
            ->get(['purpose', 'actual', 'input_tokens', 'created_at']);
        foreach ($recentCalls as $call) {
            $call->created_at = Carbon::parse($call->created_at)->utc();
        }

        return view('profile-usage', [
            'callCount' => $activity->sum('calls'),
            'totalCost' => $activity->sum('cost'),
            'activity' => $activity,
            'weeks' => $weeks,
            'recentCalls' => $recentCalls,
        ]);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function passwordRules(): array
    {
        return ['bail', 'required', 'string', 'min:12', 'confirmed', 'not_regex:/\x00/', function ($attribute, $value, $fail) {
            if (strlen($value) > 72) {
                $fail('Use a password at most 72 bytes long.');
            }
        }];
    }

    private function invitation(string $token)
    {
        return DB::table('invitations')
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now());
    }
}
