<?php

namespace Tests\Unit;

use App\Mail\ReplyToCustomer;
use App\Thread;
use Tests\TestCase;

class ReplyFromFirstAliasTest extends TestCase
{
    const HOST = 'host@example.com';

    protected function aliases(array $extra = ['a@example.com', 'b@example.com'])
    {
        $list = [self::HOST => 'Host'];
        foreach ($extra as $email) {
            $list[$email] = '';
        }

        return $list;
    }

    protected function firstEmail(array $to, array $cc = [])
    {
        $thread = new Thread();
        $thread->type = Thread::TYPE_CUSTOMER;
        $thread->to = json_encode($to);
        $thread->cc = json_encode($cc);

        return $thread;
    }

    public function testFirstEmailToOneAlias()
    {
        $this->assertSame('a@example.com', ReplyToCustomer::aliasOfFirstEmail(
            $this->firstEmail(['a@example.com']), $this->aliases(), self::HOST
        ));
    }

    public function testFirstEmailToTwoAliasesFirstListedWins()
    {
        $this->assertSame('b@example.com', ReplyToCustomer::aliasOfFirstEmail(
            $this->firstEmail(['b@example.com', 'a@example.com']), $this->aliases(), self::HOST
        ));
        $this->assertSame('b@example.com', ReplyToCustomer::aliasOfFirstEmail(
            $this->firstEmail(['x@example.com'], ['b@example.com', 'a@example.com']), $this->aliases(), self::HOST
        ));
    }

    public function testFirstEmailToTheHostIsNotRewritten()
    {
        $this->assertSame('', ReplyToCustomer::aliasOfFirstEmail(
            $this->firstEmail([self::HOST]), $this->aliases(), self::HOST
        ));
    }

    public function testOldThreadWithPastAgentRepliesStillGetsTheAlias()
    {
        // The first customer email is what counts, not the newest agent reply.
        $agent_reply = new Thread();
        $agent_reply->type = Thread::TYPE_MESSAGE;
        $agent_reply->from = '';
        $this->assertSame('', ReplyToCustomer::aliasOfFirstEmail($agent_reply, $this->aliases(), self::HOST));

        $this->assertSame('a@example.com', ReplyToCustomer::aliasOfFirstEmail(
            $this->firstEmail(['a@example.com']), $this->aliases(), self::HOST
        ));
    }

    public function testAliasRemovedFromTheListIsNotRewritten()
    {
        $this->assertSame('', ReplyToCustomer::aliasOfFirstEmail(
            $this->firstEmail(['a@example.com']), $this->aliases(['b@example.com']), self::HOST
        ));
    }

    public function testBuildUsesTheHelperOnlyWhenFromIsEmpty()
    {
        $src = file_get_contents(__DIR__.'/../../app/Mail/ReplyToCustomer.php');
        $this->assertMatchesRegularExpression("/if \(\\\$from_alias === ''\) \{\s+\\\$first_thread/", $src);
    }
}
