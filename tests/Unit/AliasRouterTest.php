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

    public function testTwoAliasesInOneMessageImportOnceIntoTheFirstMatch()
    {
        [$host, $aliases, $onboarding] = $this->setUpRoutes();
        $this->assertSame($onboarding, AliasRouter::resolve($host, $aliases, ['onboarding@example.com', 'campaigns@example.com']));
    }

    public function testHeaderAddressesReadsEveryOccurrenceInOrder()
    {
        $raw = "Delivered-To: onboarding@example.com\r\nReceived: by x\r\nDelivered-To: tars@example.com\r\n"
            ."X-Original-To: Campaigns@Example.com\r\nTo: a@example.org\r\n";
        $this->assertSame(
            ['onboarding@example.com', 'tars@example.com', 'campaigns@example.com'],
            AliasRouter::headerAddresses($raw, ['Delivered-To', 'X-Original-To'])
        );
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
}
