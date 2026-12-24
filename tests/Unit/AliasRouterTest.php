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
        $host = $this->box('host@example.com');
        $first = $this->box('first@example.com');
        $second = $this->box('second@example.com');

        return [$host, ['first@example.com' => $first, 'second@example.com' => $second], $first, $second];
    }

    public function testNoAliasRowsReturnsTheMailboxUntouched()
    {
        $host = $this->box('host@example.com');
        $this->assertSame($host, AliasRouter::resolve($host, [], ['first@example.com']));
    }

    public function testDeliveredToWinsOverTo()
    {
        [$host, $aliases, $first, $second] = $this->setUpRoutes();
        $this->assertSame($first, AliasRouter::resolve($host, $aliases, ['first@example.com', 'second@example.com']));
    }

    public function testBccFallsThroughToDeliveredTo()
    {
        [$host, $aliases, $first] = $this->setUpRoutes();
        // To names someone else; only Delivered-To carries the alias.
        $this->assertSame($first, AliasRouter::resolve($host, $aliases, ['first@example.com', 'someone@example.org']));
    }

    public function testCcMatchesWhenNoHeaderDoes()
    {
        [$host, $aliases, , $second] = $this->setUpRoutes();
        $this->assertSame($second, AliasRouter::resolve($host, $aliases, ['x@example.org', 'Second@Example.com']));
    }

    public function testNoMatchGoesToHost()
    {
        [$host, $aliases] = $this->setUpRoutes();
        $this->assertSame($host, AliasRouter::resolve($host, $aliases, ['host@example.com', 'x@example.org']));
    }

    public function testAThreadInAnAddressedMailboxWins()
    {
        [$host, $aliases, $first, $second] = $this->setUpRoutes();
        // Addressed to both; the referenced thread sits in second.
        $this->assertSame($second, AliasRouter::resolve($host, $aliases, ['first@example.com', 'second@example.com'], [$second]));
    }

    public function testAnAddressedAliasBeatsAThreadInAnotherMailbox()
    {
        [$host, $aliases, $first, $second] = $this->setUpRoutes();
        // IT 6286 point 3: addressed only to first, the thread is in second.
        $this->assertSame($first, AliasRouter::resolve($host, $aliases, ['first@example.com'], [$second]));
    }

    public function testAnUnaddressedThreadInTheHostGroupIsTheFallback()
    {
        [$host, $aliases, , $second] = $this->setUpRoutes();
        $this->assertSame($second, AliasRouter::resolve($host, $aliases, ['x@example.org'], [$second]));
    }

    public function testThreadMailboxOutsideTheHostIsIgnored()
    {
        [$host, $aliases, $first] = $this->setUpRoutes();
        $moved = $this->box('other@example.com');
        $this->assertSame($first, AliasRouter::resolve($host, $aliases, ['first@example.com'], [$moved]));
        $this->assertSame($host, AliasRouter::resolve($host, $aliases, ['x@example.org'], [$moved]));
    }

    public function testThreadMailboxOfTheHostIsKept()
    {
        [$host, $aliases, $first] = $this->setUpRoutes();
        // The message names the host and an alias; the thread is in the host: the host keeps it.
        $this->assertSame($host, AliasRouter::resolve($host, $aliases, ['host@example.com', 'first@example.com'], [$host]));
    }

    public function testOtherAliasesListsTheRestOnce()
    {
        [$host, $aliases, $first, $second] = $this->setUpRoutes();
        $candidates = ['first@example.com', 'Second@example.com', 'second@example.com', 'x@example.org'];
        $this->assertSame([$second], AliasRouter::otherAliases($first, $aliases, $candidates));
        $this->assertSame([], AliasRouter::otherAliases($first, $aliases, ['first@example.com']));
    }

    public function testOtherAliasesComparesByIdNotByObject()
    {
        [$host, $aliases, $first, $second] = $this->setUpRoutes();
        $first->id = 7;
        $second->id = 8;
        $same_row = clone $first; // a second object for the same row
        $this->assertSame([$second], AliasRouter::otherAliases($same_row, $aliases, ['first@example.com', 'second@example.com']));
    }

    public function testTwoAliasesInOneMessageImportOnceIntoTheFirstMatch()
    {
        [$host, $aliases, $first] = $this->setUpRoutes();
        $this->assertSame($first, AliasRouter::resolve($host, $aliases, ['first@example.com', 'second@example.com']));
    }

    public function testHeaderAddressesFirstOnlyIgnoresLinesBelowTheTopmost()
    {
        $raw = "Delivered-To: host@example.com\r\nReceived: by x\r\nDelivered-To: second@example.com\r\n"
            ."X-Original-To: first@example.com\r\nTo: a@example.org\r\n";
        $this->assertSame(
            ['host@example.com'],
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
        $raw = "X-Original-To:\r\n first@example.com\r\n";
        $this->assertSame(['first@example.com'], AliasRouter::headerAddresses($raw, ['X-Original-To']));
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
        $box = $this->box('host@example.com');
        $this->assertSame($box, \Eventy::filter('fetch_emails.mailbox_for_message_unregistered', $box, null));
    }

    public function testFilterWithNoAliasRowsReturnsTheSameMailbox()
    {
        $ref = new \ReflectionProperty(AliasRouter::class, 'alias_cache');
        $ref->setAccessible(true);
        $ref->setValue(null, []);
        $box = $this->box('host@example.com');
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
        $box->email = 'first@example.com';
        $command->processMessage($this->stubMessage(), 'id@example.com', $box, [], true);
        $this->assertSame(0, $calls);
    }

    public function testProcessMessageRunsTheHookForANormalMessage()
    {
        $calls = 0;
        $this->countHook($calls);
        $command = $this->command();
        $box = new \App\Mailbox();
        $box->email = 'host@example.com';
        $command->processMessage($this->stubMessage(), 'id@example.com', $box, [], false);
        $this->assertSame(1, $calls);
    }

    public function testAThrowingHookKeepsTheOriginalMailbox()
    {
        \Eventy::addFilter('fetch_emails.mailbox_for_message', function () {
            throw new \RuntimeException('boom');
        }, 4, 2);
        $command = $this->command();
        $box = new \App\Mailbox();
        $box->email = 'host@example.com';
        [$routed, $extras] = $command->routeMailbox($box, $this->stubMessage(), false);
        $this->assertSame($box, $routed);
        $this->assertSame([], $extras);
    }
}
