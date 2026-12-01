<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Feature;

use Atannex\Terminal\Enums\Permission;
use Atannex\Terminal\Enums\SessionStatus;
use Atannex\Terminal\Exceptions\TerminalDriverException;
use Atannex\Terminal\Exceptions\TerminalSessionException;
use Atannex\Terminal\Facades\Terminal;
use Atannex\Terminal\Terminal as Hooks;
use Atannex\Terminal\Tests\Fixtures\EchoDriver;
use Atannex\Terminal\Tests\TestCase;

/** The API an app uses from its own code, behind the Terminal facade. */
class ApiTest extends TestCase
{
    public function test_a_session_is_created_used_and_terminated_from_code(): void
    {
        $this->liveSessionsPossible();
        $user = $this->user();

        $session = Terminal::create(['user' => $user, 'target' => 'local', 'cols' => 80, 'rows' => 24]);
        $this->assertSame(SessionStatus::Running, $session->status());
        $this->assertSame('local', $session->target());

        $session->write("echo from-code-\$((3*3))\n");
        $this->eventually(fn () => str_contains($session->read()['data'], 'from-code-9'));

        $this->assertSame($session->id(), Terminal::session($session->id(), $user)?->id());
        $this->assertNull(Terminal::session($session->id(), $this->user()), 'Not for someone else.');
        $this->assertCount(1, Terminal::sessions($user));
        $this->assertCount(1, Terminal::active());

        $session->terminate();
        $this->assertSame(SessionStatus::Terminated, $session->status());
        $this->assertCount(0, Terminal::active());

        $this->expectException(TerminalSessionException::class);
        $session->write("id\n");
    }

    public function test_a_session_needs_an_owner(): void
    {
        $this->expectException(TerminalSessionException::class);

        Terminal::create(['target' => 'local']);
    }

    public function test_custom_drivers_can_be_added(): void
    {
        $this->liveSessionsPossible();
        Terminal::extend('echo', fn () => new EchoDriver);
        config(['terminal.targets.custom' => ['driver' => 'echo', 'greeting' => 'hello']]);

        $session = Terminal::create(['owner' => 'tests', 'target' => 'custom']);
        $this->eventually(fn () => str_contains($session->read()['data'], 'custom-driver-hello'));
        $this->assertSame('echo', $session->driver());
        $session->terminate();

        config(['terminal.targets.broken' => ['driver' => 'echo', 'broken' => true]]);
        $this->expectException(TerminalDriverException::class);
        Terminal::create(['owner' => 'tests', 'target' => 'broken']);
    }

    public function test_unknown_drivers_and_targets_are_errors(): void
    {
        config(['terminal.targets.odd' => ['driver' => 'no-such-driver']]);

        $this->assertThrows(fn () => Terminal::create(['owner' => 'tests', 'target' => 'nope']), TerminalDriverException::class);
        $this->assertThrows(fn () => Terminal::create(['owner' => 'tests', 'target' => 'odd']), TerminalDriverException::class);
    }

    public function test_permissions_can_be_checked_from_code(): void
    {
        Hooks::auth(fn ($user, Permission $permission) => $permission === Permission::View);
        $user = $this->user();

        $this->assertTrue(Terminal::allows($user, Permission::View));
        $this->assertFalse(Terminal::allows($user, Permission::Open));
        $this->assertSame([], Terminal::targetsFor($user));
    }

    public function test_the_mode_and_transport_are_reported(): void
    {
        $this->assertContains(Terminal::mode(), ['interactive', 'command']);
        $this->assertSame('stream', Terminal::transport()->name());

        config(['terminal.mode' => 'command']);
        $this->assertSame('command', Terminal::mode());
    }
}
