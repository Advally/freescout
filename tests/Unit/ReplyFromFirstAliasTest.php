<?php

namespace Tests\Unit;

use App\Conversation;
use App\Mail\ReplyToCustomer;
use App\Mailbox;
use App\Thread;
use Tests\TestCase;

class ReplyFromFirstAliasTest extends TestCase
{
    const HOST = 'host@example.com';

    protected function mailbox($aliases = 'a@example.com,b@example.com', $aliases_reply = 1)
    {
        $mailbox = new Mailbox();
        $mailbox->name = 'Host';
        $mailbox->email = self::HOST;
        $mailbox->aliases = $aliases;
        $mailbox->aliases_reply = $aliases_reply;

        return $mailbox;
    }

    protected function firstEmail(array $to, array $cc = [])
    {
        $thread = new Thread();
        $thread->type = Thread::TYPE_CUSTOMER;
        $thread->to = json_encode($to);
        $thread->cc = json_encode($cc);

        return $thread;
    }

    protected function agentReply($from = '')
    {
        $thread = new Thread();
        $thread->type = Thread::TYPE_MESSAGE;
        $thread->from = $from;

        return $thread;
    }

    /** The call site: what ReplyToCustomer::build() asks for. */
    protected function resolve(Mailbox $mailbox, Thread $reply, $first_thread)
    {
        $mail = new ReplyToCustomer(new Conversation(), collect([$reply]), [], $mailbox, 'Subject');

        return $mail->resolveFromAlias($reply, $first_thread);
    }

    // The traced case: "Allow to reply from aliases" off, first email to a@example.com.
    public function testRepliesFromAliasesOffKeepsTheHostAddress()
    {
        $this->assertSame('', $this->resolve(
            $this->mailbox('a@example.com,b@example.com', 0),
            $this->agentReply(), $this->firstEmail(['a@example.com'])
        ));
        $this->assertSame('', $this->mailbox('a@example.com', 0)->aliasOfFirstEmail($this->firstEmail(['a@example.com'])));
    }

    public function testRepliesFromAliasesOnUsesTheAliasOfTheFirstEmail()
    {
        $this->assertSame('a@example.com', $this->resolve(
            $this->mailbox(), $this->agentReply(), $this->firstEmail(['a@example.com'])
        ));
    }

    public function testFirstListedAliasWinsToThenCc()
    {
        $this->assertSame('b@example.com', $this->mailbox()->aliasOfFirstEmail($this->firstEmail(['b@example.com', 'a@example.com'])));
        $this->assertSame('b@example.com', $this->mailbox()->aliasOfFirstEmail($this->firstEmail(['x@example.com'], ['b@example.com', 'a@example.com'])));
    }

    public function testFirstEmailToTheHostIsNotRewritten()
    {
        $this->assertSame('', $this->resolve(
            $this->mailbox(), $this->agentReply(), $this->firstEmail([self::HOST])
        ));
    }

    // The form shows no choice when only the host address is left.
    public function testMailboxWithNoAliasesGivesNothing()
    {
        $this->assertSame('', $this->mailbox('', 1)->aliasOfFirstEmail($this->firstEmail(['a@example.com'])));
        $this->assertSame('', $this->resolve($this->mailbox('', 1), $this->agentReply(), $this->firstEmail([self::HOST])));
    }

    public function testAliasRemovedFromTheListIsNotRewritten()
    {
        $this->assertSame('', $this->resolve(
            $this->mailbox('b@example.com'), $this->agentReply(), $this->firstEmail(['a@example.com'])
        ));
    }

    public function testFromAlreadySetIsKept()
    {
        $this->assertSame('b@example.com', $this->resolve(
            $this->mailbox(), $this->agentReply('b@example.com'), $this->firstEmail(['a@example.com'])
        ));
        // Kept even with the setting off: the send gate in build() handles that case.
        $this->assertSame('b@example.com', $this->resolve(
            $this->mailbox('a@example.com,b@example.com', 0), $this->agentReply('b@example.com'), $this->firstEmail(['a@example.com'])
        ));
    }

    public function testFirstThreadThatIsNotACustomerEmailGivesNothing()
    {
        $this->assertSame('', $this->mailbox()->aliasOfFirstEmail($this->agentReply()));
        $this->assertSame('', $this->mailbox()->aliasOfFirstEmail(null));
    }
}
