<?php

declare(strict_types=1);

namespace Atannex\Terminal\Tests\Unit;

use Atannex\Terminal\Enums\Permission;
use Atannex\Terminal\Security\Authorizer;
use Atannex\Terminal\Security\OriginValidator;
use Atannex\Terminal\Targets\Target;
use Atannex\Terminal\Terminal;
use Atannex\Terminal\Tests\TestCase;
use Atannex\Terminal\Transport\PusherSigner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SecurityTest extends TestCase
{
    public function test_the_authorizer_denies_everyone_by_default(): void
    {
        Terminal::auth(null);
        $authorizer = new Authorizer($this->app['Illuminate\Contracts\Auth\Access\Gate'], []);

        foreach (Permission::cases() as $permission) {
            $this->assertFalse($authorizer->allows($this->user(), $permission));
            $this->assertFalse($authorizer->allows(null, $permission));
        }
    }

    public function test_the_authorizer_follows_its_order(): void
    {
        Terminal::auth(null);
        $user = $this->user(['email' => 'listed@example.com']);
        $gate = $this->app['Illuminate\Contracts\Auth\Access\Gate'];

        $this->assertTrue((new Authorizer($gate, ['listed@example.com']))->allows($user, Permission::Write));
        $this->assertTrue((new Authorizer($gate, [(string) $user->id]))->allows($user, Permission::Write));

        Gate::define('viewTerminal', fn () => true);
        Gate::define('terminal.terminate', fn () => false);
        $authorizer = new Authorizer($gate, []);
        $this->assertTrue($authorizer->allows($user, Permission::Write));
        $this->assertFalse($authorizer->allows($user, Permission::Terminate));

        // The callback wins over everything.
        Terminal::auth(fn () => false);
        $this->assertFalse((new Authorizer($gate, ['listed@example.com']))->allows($user, Permission::View));
    }

    public function test_a_targets_ability_is_required_as_well(): void
    {
        $authorizer = new Authorizer($this->app['Illuminate\Contracts\Auth\Access\Gate'], []);
        $target = Target::fromConfig('prod', ['driver' => 'ssh', 'ability' => 'terminal.prod']);
        $user = $this->user();

        $this->assertFalse($authorizer->allowsTarget($user, $target), 'An ability that is not defined does not pass.');
        Gate::define('terminal.prod', fn ($u, $t) => $t->name === 'prod');
        $this->assertTrue($authorizer->allowsTarget($user, $target));
    }

    public function test_origins_are_checked(): void
    {
        $validator = new OriginValidator(['https://admin.example.com'], 'https://app.example.com');
        $request = fn (array $headers) => tap(Request::create('https://app.example.com/terminal/run', 'POST'), fn ($r) => $r->headers->add($headers));

        $this->assertTrue($validator->valid($request(['Origin' => 'https://app.example.com'])));
        $this->assertTrue($validator->valid($request(['Origin' => 'https://ADMIN.example.com/'])));
        $this->assertTrue($validator->valid($request(['Referer' => 'https://app.example.com/admin'])));
        $this->assertTrue($validator->valid($request([])), 'Not from a page: left to CSRF.');
        $this->assertFalse($validator->valid($request(['Origin' => 'https://app.example.com.evil.net'])));
        $this->assertFalse($validator->valid($request(['Origin' => 'http://app.example.com'])));
        $this->assertFalse($validator->valid($request(['Origin' => 'null'])));
        $this->assertFalse($validator->valid($request(['Referer' => 'https://evil.net/x'])));
    }

    public function test_pusher_signatures_match_the_protocol(): void
    {
        $signer = new PusherSigner('278d425bdf160c739803', '7ad3773142a6692b25b8');

        // The worked example from Pusher's documentation for private-channel auth.
        $this->assertSame('278d425bdf160c739803:58df8b0c36d6982b82c3ecf6b4662e34fe8c25bba48f5369f135bf843651c3a4', $signer->channelAuth('1234.1234', 'private-foobar'));

        $query = $signer->query('POST', '/apps/3/events', '{"name":"foo"}', 1353088179);
        $this->assertSame(['auth_key', 'auth_timestamp', 'auth_version', 'body_md5', 'auth_signature'], array_keys($query));
        $this->assertSame(md5('{"name":"foo"}'), $query['body_md5']);

        $this->assertTrue(PusherSigner::validSocketId('123.456'));
        $this->assertFalse(PusherSigner::validSocketId('123.456:private-x'));
    }
}
