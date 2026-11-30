<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Attendance\Actions\EndDay;
use App\Domain\Attendance\Actions\StartBreak;
use App\Domain\Attendance\Actions\StartWork;
use App\Domain\Attendance\Services\Reconciler;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    private const ROLE_ORDER = ['management', 'hr', 'team_lead', 'employee'];

    public function create(): Response
    {
        $demo = app()->environment(['local', 'development', 'dev', 'testing'])
            ? User::staff()->where('must_change_password', false)->get(['name', 'email', 'role'])
                ->sortBy([fn ($a, $b) => array_search($a->role, self::ROLE_ORDER) <=> array_search($b->role, self::ROLE_ORDER), fn ($a, $b) => strcmp($a->name, $b->name)])
                ->map->only(['name', 'email', 'role'])->values()
            : [];

        return Inertia::render('Auth/LoginPage', ['demo_accounts' => $demo]);
    }

    public function store(Request $request, StartWork $startWork): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'confirm_overtime' => ['sometimes', 'boolean'],
        ]);

        // Failed attempts are limited to five a minute per email and IP; successful sign-ins do not count.
        $throttleKey = 'login|'.strtolower(trim($data['email'])).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            throw ValidationException::withMessages(['email' => 'Too many attempts. Try again in '.RateLimiter::availableIn($throttleKey).' seconds']);
        }

        $user = User::with('employee')->whereRaw('LOWER(email) = ?', [strtolower(trim($data['email']))])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($throttleKey, 60);
            throw ValidationException::withMessages(['email' => 'Email or password is incorrect']);
        }
        RateLimiter::clear($throttleKey);
        if ($user->isSystem()) {
            // Not staff: no attendance day starts, nothing is reconciled.
            Auth::login($user, true);
            $request->session()->regenerate();
            $user->forceFill(['last_seen_at' => now()])->save();

            return redirect()->intended(route('home'));
        }
        $employee = $user->employee;
        if (! $employee || ! in_array($employee->status, ['active', 'probation', 'on_leave'], true)) {
            throw ValidationException::withMessages(['email' => 'This account cannot sign in']);
        }

        app(Reconciler::class)($user, now(), null, false);
        $result = $startWork($employee, (bool) ($data['confirm_overtime'] ?? false));
        if ($result === StartWork::NEEDS_OVERTIME_CONFIRM) {
            return back()->withErrors(['needs_overtime_confirm' => 'You ended your day already. Start an overtime session?'])
                ->withInput($request->only('email'));
        }

        if ($result === StartWork::NEEDS_LEAVE_CONFIRM) {
            // On approved leave: sign in without starting work; My day offers to end the leave.
            Auth::login($user, true);
            $request->session()->regenerate();
            $user->forceFill(['last_seen_at' => now()])->save();

            return redirect()->route('attendance.my-day')->with('error', "You're on approved leave today, so your work day was not started. Start work from My day to end your leave early.");
        }

        Auth::login($user, true);
        $request->session()->regenerate();
        $user->forceFill(['last_seen_at' => now()])->save();

        return redirect()->intended(route('home'));
    }

    public function destroy(Request $request, StartBreak $startBreak, EndDay $endDay): RedirectResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['break', 'end_day'])],
            'break_category' => ['nullable', Rule::in(['short', 'tea', 'lunch', 'official', 'signed_out'])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $employee = $request->user()->employee;
        if ($employee) {
            if ($data['mode'] === 'break') {
                $startBreak($employee, $data['break_category'] ?? 'signed_out', $data['note'] ?? null, 'logout');
            } else {
                $endDay($employee);
            }
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
