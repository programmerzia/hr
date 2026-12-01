<?php

use App\Domain\Attendance\Services\DayState;
use App\Support\TempPassword;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/** The headers a current client's background heartbeat sends (plain fetch, not an Inertia visit). */
function beatHeaders(): array
{
    return ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];
}

it('answers a JSON heartbeat with the fresh attendance and badges props', function () {
    $u = makeUser();
    $this->post(route('login.store'), ['email' => $u->email, 'password' => 'password']);
    $this->travel(1)->minutes();

    $this->postJson(route('heartbeat'), ['last_activity_at' => now()->toIso8601String()], beatHeaders())
        ->assertOk()
        ->assertJsonStructure(['attendance' => ['day', 'open_segment', 'policy', 'work_seconds', 'server_time', 'start_prompt'], 'badges']);
    expect(DayState::find($u->employee)->status)->toBe('working');
});

it('still redirects back for a heartbeat sent as an Inertia visit by a tab on the old build', function () {
    $u = makeUser();
    $this->actingAs($u)->from('/my-day')->post(route('heartbeat'), [], ['X-Inertia' => 'true'])->assertRedirect('/my-day');
});

it('tells a signed-out JSON heartbeat 401 so the tab reloads to sign-in, never a page', function () {
    $this->postJson(route('heartbeat'), [], beatHeaders())->assertUnauthorized();
});

it('sends a tab that landed on GET /heartbeat home instead of a 405', function () {
    $this->actingAs(makeUser())->get('/heartbeat')->assertRedirect(route('home'));
    auth()->logout();
    $this->get('/heartbeat')->assertRedirect(route('login'));
});

it('keeps a failed Inertia post on its page with a message instead of an error page at the post URL', function () {
    config(['app.debug' => false]);
    Route::middleware(['web', 'auth'])->post('/__test/boom', fn () => throw new RuntimeException('db went away'));
    $u = makeUser();

    $this->actingAs($u)->from('/my-day')->post('/__test/boom', [], ['X-Inertia' => 'true'])
        ->assertStatus(303)->assertRedirect('/my-day')
        ->assertSessionHas('error', 'Something went wrong and it was not saved. Try again in a minute.');
    // A full page (non-Inertia) GET still gets the error page.
    Route::middleware(['web', 'auth'])->get('/__test/boom-page', fn () => throw new RuntimeException('x'));
    $this->actingAs($u)->get('/__test/boom-page')->assertStatus(500)
        ->assertInertia(fn (Assert $p) => $p->component('Errors/Error', false)->where('status', 500));
});

it('turns a refused Inertia action into a message on the same page', function () {
    config(['app.debug' => false]);
    $hr = makeUser('hr');
    $admin = makeUser('management');

    $this->actingAs($hr)->from(route('people.profile', $admin->employee))
        ->post(route('people.reset-password', $admin->employee), [], ['X-Inertia' => 'true'])
        ->assertRedirect(route('people.profile', $admin->employee))
        ->assertSessionHas('error', 'You do not have permission to do that.');
    expect(password_verify('password', $admin->fresh()->password))->toBeTrue();
});

it('shows Reset password and Edit only to people who may use them', function () {
    $hr = makeUser('hr');
    $admin = makeUser('management');
    $emp = makeUser();

    $this->actingAs($hr)->get(route('people.profile', $admin->employee))
        ->assertInertia(fn (Assert $p) => $p->where('can', ['update' => false, 'reset_password' => false]));
    $this->actingAs($hr)->get(route('people.profile', $emp->employee))
        ->assertInertia(fn (Assert $p) => $p->where('can', ['update' => true, 'reset_password' => true]));
    $this->actingAs($admin)->get(route('people.profile', $admin->employee))
        ->assertInertia(fn (Assert $p) => $p->where('can.reset_password', false));
});

it('makes temporary passwords that are long, mixed and unambiguous', function () {
    $seen = [];
    foreach (range(1, 200) as $_) {
        $p = TempPassword::make();
        expect($p)->toMatch('/^[A-HJ-NP-Za-km-z2-9]{4}-[A-HJ-NP-Za-km-z2-9]{4}-[A-HJ-NP-Za-km-z2-9]{4}$/')
            ->toMatch('/[A-Z]/')->toMatch('/[a-z]/')->toMatch('/[2-9]/');
        $seen[$p] = true;
    }
    expect($seen)->toHaveCount(200);
});
