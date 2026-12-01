<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Feature;

use Atannex\Terminal\Enums\Permission;
use Atannex\Terminal\Events\TerminalAccessDenied;
use Atannex\Terminal\Terminal;
use Atannex\Terminal\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

class AccessTest extends TestCase
{
    public function test_it_is_off_by_default(): void
    {
        $defaults = require __DIR__.'/../../config/terminal.php';

        $this->assertFalse($defaults['enabled']);
        $this->assertTrue($defaults['security']['confirm_password']);
        $this->assertTrue($defaults['security']['validate_origin']);
        $this->assertFalse($defaults['audit']['commands']);
        $this->assertSame([], $defaults['authorization']['allow_users']);
    }

    public function test_switched_off_nothing_is_there(): void
    {
        config(['terminal.enabled' => false]);

        $this->signedIn()->get('/terminal')->assertNotFound();
        $this->postJson('/terminal/sessions')->assertNotFound();
        $this->postJson('/terminal/run', ['command' => 'id'])->assertNotFound();
        $this->get('/terminal/assets/terminal.js')->assertNotFound();
        $this->assertSame('', trim((string) $this->blade('<x-terminal />')));
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/terminal')->assertRedirect('/login');
        $this->postJson('/terminal/sessions')->assertUnauthorized();
    }

    public function test_nobody_may_use_it_until_the_app_says_who(): void
    {
        Terminal::auth(null);
        Event::fake([TerminalAccessDenied::class]);

        $user = $this->user();
        $this->signedIn($user)->get('/terminal')->assertForbidden();
        $this->postJson('/terminal/sessions')->assertForbidden();
        $this->assertSame('', trim((string) $this->blade('<x-terminal />')));

        Event::assertDispatched(TerminalAccessDenied::class);
        $this->assertDatabaseHas('terminal_audit_logs', ['event' => 'access denied', 'user_id' => (string) $user->id]);
    }

    public function test_a_gate_before_hook_alone_does_not_open_it(): void
    {
        Terminal::auth(null);
        Gate::before(fn () => true);

        $this->signedIn()->get('/terminal')->assertForbidden();
    }

    public function test_the_auth_callback_decides_each_permission(): void
    {
        $asked = [];
        Terminal::auth(function ($user, Permission $permission, array $context) use (&$asked) {
            $asked[] = $permission;

            return $permission !== Permission::Write;
        });

        $this->signedIn()->get('/terminal')->assertOk();
        $this->postJson('/terminal/run', ['command' => 'echo hi'])->assertForbidden();
        $this->assertContains(Permission::View, $asked);
        $this->assertContains(Permission::Write, $asked);
    }

    public function test_a_view_terminal_gate_covers_every_permission(): void
    {
        Terminal::auth(null);
        Gate::define('viewTerminal', fn ($user) => $user->name === 'Root');

        $this->signedIn()->get('/terminal')->assertForbidden();
        $this->signedIn($this->user(['name' => 'Root']))->get('/terminal')->assertOk();
    }

    public function test_a_gate_ability_per_permission_wins_over_view_terminal(): void
    {
        Terminal::auth(null);
        Gate::define('viewTerminal', fn () => true);
        Gate::define('terminal.write', fn () => false);

        $this->signedIn()->get('/terminal')->assertOk();
        $this->postJson('/terminal/run', ['command' => 'echo hi'])->assertForbidden();
    }

    public function test_listed_users_are_allowed(): void
    {
        Terminal::auth(null);
        config(['terminal.authorization.allow_users' => ['boss@example.com']]);

        $this->signedIn()->get('/terminal')->assertForbidden();
        $this->signedIn($this->user(['email' => 'boss@example.com']))->get('/terminal')->assertOk();
    }

    public function test_a_target_can_ask_for_its_own_ability(): void
    {
        config(['terminal.targets.secret' => ['driver' => 'local', 'label' => 'Secret', 'ability' => 'terminal.secret']]);

        $this->signedIn()->postJson('/terminal/sessions', ['target' => 'secret'])->assertForbidden();
        $this->postJson('/terminal/run', ['command' => 'echo hi', 'target' => 'secret'])->assertForbidden();
        $this->assertNotContains('secret', array_map(fn ($t) => $t->name, $this->terminal()->targetsFor(auth()->user())));

        Gate::define('terminal.secret', fn () => true);
        $this->assertContains('secret', array_map(fn ($t) => $t->name, $this->terminal()->targetsFor(auth()->user())));
    }

    public function test_unknown_targets_are_refused(): void
    {
        $this->signedIn()->postJson('/terminal/sessions', ['target' => 'nope'])->assertStatus(422);
        $this->postJson('/terminal/sessions', ['target' => '../etc'])->assertStatus(422);
        $this->postJson('/terminal/run', ['command' => 'id', 'target' => 'nope'])->assertStatus(422);
    }

    public function test_addresses_outside_the_allow_list_are_refused(): void
    {
        config(['terminal.security.allowed_ips' => ['10.0.0.0/8']]);

        $this->signedIn()->get('/terminal')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])->get('/terminal')->assertOk();
    }

    public function test_changes_must_come_from_this_site(): void
    {
        $this->signedIn();

        $this->withHeaders(['Origin' => 'https://evil.example'])->postJson('/terminal/run', ['command' => 'echo hi'])->assertForbidden();
        $this->withHeaders(['Origin' => 'null'])->postJson('/terminal/run', ['command' => 'echo hi'])->assertForbidden();
        $this->withHeaders(['Origin' => 'http://localhost'])->postJson('/terminal/run', ['command' => 'echo hi'])->assertOk();

        config(['terminal.security.allowed_origins' => ['https://admin.example']]);
        $this->withHeaders(['Origin' => 'https://admin.example'])->postJson('/terminal/run', ['command' => 'echo hi'])->assertOk();
    }

    public function test_the_password_is_asked_for_first_and_again_after_a_while(): void
    {
        $this->actingAs($this->user());

        $this->get('/terminal')->assertRedirect('/terminal/confirm');
        $this->postJson('/terminal/sessions')->assertStatus(423);

        $this->post('/terminal/confirm', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->post('/terminal/confirm', ['password' => 'a long enough password'])->assertRedirect('/terminal');
        $this->get('/terminal')->assertOk();

        $this->withSession(['terminal.password_confirmed_at' => time() - 3600])->get('/terminal')->assertRedirect('/terminal/confirm');
    }

    public function test_the_password_page_returns_only_to_this_site(): void
    {
        $this->actingAs($this->user())->get('/terminal/confirm?back=/admin/tools')->assertOk();
        $this->post('/terminal/confirm', ['password' => 'a long enough password'])->assertRedirect('/admin/tools');

        $this->withSession(['terminal.password_confirmed_at' => 0])->get('/terminal/confirm?back=//evil.example')->assertOk();
        $this->post('/terminal/confirm', ['password' => 'a long enough password'])->assertRedirect('/terminal');
    }

    public function test_the_page_and_component_carry_the_terminal(): void
    {
        $this->signedIn();
        $html = (string) $this->blade('<x-terminal height="60vh" /><x-terminal />');
        $this->assertSame(1, substr_count($html, 'terminal.js'));
        $this->assertSame(2, substr_count($html, 'data-terminal='));
        $this->assertStringContainsString('--atx-height: 60vh', $html);
        $this->assertStringContainsString('&quot;targets&quot;:[{&quot;name&quot;:&quot;local&quot;', $html, 'The browser gets its settings.');

        $this->get('/terminal')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('data-terminal', false)
            ->assertSee('/terminal/assets/terminal.js?v=', false);

        $this->get('/terminal/assets/terminal.js')->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');
        $this->get('/terminal/assets/nope.js')->assertNotFound();
    }

    public function test_requests_are_rate_limited(): void
    {
        config(['terminal.security.rate_limits.command' => 2]);
        $this->signedIn();

        $this->postJson('/terminal/run', ['command' => 'true'])->assertOk();
        $this->postJson('/terminal/run', ['command' => 'true'])->assertOk();
        $this->postJson('/terminal/run', ['command' => 'true'])->assertStatus(429);
    }

    public function test_access_is_audited_in_the_database(): void
    {
        $this->assertSame(0, DB::table('terminal_audit_logs')->count());
        Terminal::auth(fn ($user, Permission $p) => $p === Permission::View);

        $this->signedIn()->postJson('/terminal/run', ['command' => 'id'])->assertForbidden();

        $this->assertDatabaseHas('terminal_audit_logs', ['event' => 'access denied']);
    }
}
