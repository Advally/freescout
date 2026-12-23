<?php

namespace Tests\Unit;

use App\Misc\AliasRouter;
use Tests\TestCase;

class AliasRouterTest extends TestCase
{
    protected function box($email)
    {
        return (object) ['email' => $email];
    }

    protected function setUpRoutes()
    {
        $host = $this->box('tars@example.com');
        $onboarding = $this->box('onboarding@example.com');
        $campaigns = $this->box('campaigns@example.com');

        return [$host, ['onboarding@example.com' => $onboarding, 'campaigns@example.com' => $campaigns], $onboarding, $campaigns];
    }

    public function testNoAliasRowsReturnsTheMailboxUntouched()
    {
        $host = $this->box('tars@example.com');
        $this->assertSame($host, AliasRouter::resolve($host, [], ['onboarding@example.com']));
    }

    public function testDeliveredToWinsOverTo()
    {
        [$host, $aliases, $onboarding, $campaigns] = $this->setUpRoutes();
        $this->assertSame($onboarding, AliasRouter::resolve($host, $aliases, ['onboarding@example.com', 'campaigns@example.com']));
    }

    public function testBccFallsThroughToDeliveredTo()
    {
        [$host, $aliases, $onboarding] = $this->setUpRoutes();
        // To names someone else; only Delivered-To carries the alias.
        $this->assertSame($onboarding, AliasRouter::resolve($host, $aliases, ['onboarding@example.com', 'someone@example.org']));
    }

    public function testCcMatchesWhenNoHeaderDoes()
    {
        [$host, $aliases, , $campaigns] = $this->setUpRoutes();
        $this->assertSame($campaigns, AliasRouter::resolve($host, $aliases, ['x@example.org', 'Campaigns@Example.com']));
    }

    public function testNoMatchGoesToHost()
    {
        [$host, $aliases] = $this->setUpRoutes();
        $this->assertSame($host, AliasRouter::resolve($host, $aliases, ['tars@example.com', 'x@example.org']));
    }

    public function testExistingThreadKeepsItsMailbox()
    {
        [$host, $aliases, $onboarding, $campaigns] = $this->setUpRoutes();
        $this->assertSame($campaigns, AliasRouter::resolve($host, $aliases, ['onboarding@example.com'], $campaigns));
    }

    public function testThreadMailboxOutsideTheHostIsIgnored()
    {
        [$host, $aliases, $onboarding] = $this->setUpRoutes();
        $moved = $this->box('other@example.com');
        $this->assertSame($onboarding, AliasRouter::resolve($host, $aliases, ['onboarding@example.com'], $moved));
        $this->assertSame($host, AliasRouter::resolve($host, $aliases, ['x@example.org'], $moved));
    }

    public function testThreadMailboxOfTheHostIsKept()
    {
        [$host, $aliases, $onboarding] = $this->setUpRoutes();
        $this->assertSame($host, AliasRouter::resolve($host, $aliases, ['onboarding@example.com'], $host));
    }

    public function testOtherAliasesListsTheRestOnce()
    {
        [$host, $aliases, $onboarding, $campaigns] = $this->setUpRoutes();
        $candidates = ['onboarding@example.com', 'Campaigns@example.com', 'campaigns@example.com', 'x@example.org'];
        $this->assertSame([$campaigns], AliasRouter::otherAliases($onboarding, $aliases, $candidates));
        $this->assertSame([], AliasRouter::otherAliases($onboarding, $aliases, ['onboarding@example.com']));
    }

    public function testTwoAliasesInOneMessageImportOnceIntoTheFirstMatch()
    {
        [$host, $aliases, $onboarding] = $this->setUpRoutes();
        $this->assertSame($onboarding, AliasRouter::resolve($host, $aliases, ['onboarding@example.com', 'campaigns@example.com']));
    }

    public function testHeaderAddressesFirstOnlyIgnoresLinesBelowTheTopmost()
    {
        $raw = "Delivered-To: tars@example.com\r\nReceived: by x\r\nDelivered-To: campaigns@example.com\r\n"
            ."X-Original-To: onboarding@example.com\r\nTo: a@example.org\r\n";
        $this->assertSame(
            ['tars@example.com'],
            AliasRouter::headerAddresses($raw, ['Delivered-To'], true)
        );
    }

    public function testHeaderAddressesDefaultStillReadsEveryOccurrence()
    {
        $raw = "Delivered-To: a@example.com\r\nDelivered-To: b@example.com\r\n";
        $this->assertSame(['a@example.com', 'b@example.com'], AliasRouter::headerAddresses($raw, ['Delivered-To']));
    }

    public function testHeaderAddressesHandlesFoldedLines()
    {
        $raw = "X-Original-To:\r\n onboarding@example.com\r\n";
        $this->assertSame(['onboarding@example.com'], AliasRouter::headerAddresses($raw, ['X-Original-To']));
    }

    public function testHookRunsBeforeTheMessageIdDuplicateCheck()
    {
        $src = file_get_contents(__DIR__.'/../../app/Console/Commands/FetchEmails.php');
        $hook = strpos($src, "fetch_emails.mailbox_for_message");
        $dup = strpos($src, "Thread::where('message_id', \$message_id)->first()");
        $this->assertNotFalse($hook);
        $this->assertNotFalse($dup);
        $this->assertLessThan($dup, $hook);
    }

    public function testFilterWithNoListenerLeavesTheMailboxAlone()
    {
        $box = $this->box('tars@example.com');
        $this->assertSame($box, \Eventy::filter('fetch_emails.mailbox_for_message_unregistered', $box, null));
    }

    public function testFilterWithNoAliasRowsReturnsTheSameMailbox()
    {
        $ref = new \ReflectionProperty(AliasRouter::class, 'alias_cache');
        $ref->setAccessible(true);
        $ref->setValue(null, []);
        $box = $this->box('tars@example.com');
        $this->assertSame($box, AliasRouter::filter($box, new \stdClass()));
        $this->assertSame([], AliasRouter::takeExtras());
        AliasRouter::flushCache();
    }

    protected function countHook(&$calls)
    {
        \Eventy::addFilter('fetch_emails.mailbox_for_message', function ($mailbox, $message) use (&$calls) {
            $calls++;

            return $mailbox;
        }, 5, 2);
    }

    protected function command()
    {
        $command = new \App\Console\Commands\FetchEmails();
        $ref = new \ReflectionProperty(\Illuminate\Console\Command::class, 'output');
        $ref->setAccessible(true);
        $ref->setValue($command, new \Illuminate\Console\OutputStyle(
            new \Symfony\Component\Console\Input\ArrayInput([]),
            new \Symfony\Component\Console\Output\BufferedOutput()
        ));

        return $command;
    }

    protected function stubMessage()
    {
        return new class {
            public function __call($name, $args)
            {
                if ($name === 'getHeader') {
                    return '';
                }

                return null;
            }
        };
    }

    public function testProcessMessageSkipsTheHookForAnExtraCopy()
    {
        $calls = 0;
        $this->countHook($calls);
        $command = $this->command();
        $box = new \App\Mailbox();
        $box->email = 'onboarding@example.com';
        $command->processMessage($this->stubMessage(), 'id@example.com', $box, [], true);
        $this->assertSame(0, $calls);
    }

    public function testProcessMessageRunsTheHookForANormalMessage()
    {
        $calls = 0;
        $this->countHook($calls);
        $command = $this->command();
        $box = new \App\Mailbox();
        $box->email = 'tars@example.com';
        $command->processMessage($this->stubMessage(), 'id@example.com', $box, [], false);
        $this->assertSame(1, $calls);
    }

    public function testAThrowingHookKeepsTheOriginalMailbox()
    {
        \Eventy::addFilter('fetch_emails.mailbox_for_message', function () {
            throw new \RuntimeException('boom');
        }, 4, 2);
        $command = new \App\Console\Commands\FetchEmails();
        $box = new \App\Mailbox();
        $box->email = 'tars@example.com';
        [$routed, $extras] = $command->routeMailbox($box, $this->stubMessage(), false);
        $this->assertSame($box, $routed);
        $this->assertSame([], $extras);
    }
}
