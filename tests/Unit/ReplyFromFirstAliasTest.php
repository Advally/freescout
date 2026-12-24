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

        return $mail->resolveFromAlias($reply, $first_thread, false);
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

    /**
     * A conversation whose threads() relation answers the two lookups build() makes
     * (first thread; "any earlier sent agent reply"), so no database is needed.
     * The SQL itself is not run; the where() calls are asserted instead.
     */
    protected function conversation($first_thread, $has_earlier_reply)
    {
        $relation = new class($first_thread, $has_earlier_reply) {
            public $wheres = [];
            protected $first;
            protected $earlier;

            public function __construct($first, $earlier)
            {
                $this->first = $first;
                $this->earlier = $earlier;
            }

            public function orderBy()
            {
                return $this;
            }

            public function where(...$args)
            {
                $this->wheres[] = $args;

                return $this;
            }

            public function first()
            {
                return $this->first;
            }

            public function exists()
            {
                return $this->earlier;
            }
        };

        return new class($relation) extends Conversation {
            public $relation;

            public function __construct($relation)
            {
                parent::__construct();
                $this->relation = $relation;
            }

            public function threads()
            {
                return $this->relation;
            }
        };
    }

    /** Run build() and return the From address of the message it would send. */
    protected function sentFrom(Mailbox $mailbox, $from, $first_thread, $has_earlier_reply = false)
    {
        $conversation = $this->conversation($first_thread, $has_earlier_reply);
        $reply = $this->agentReply($from);
        $reply->id = 20;
        $reply->has_attachments = false;
        $reply->setRelation('created_by_user', null);
        $reply->setRelation('conversation', $conversation);

        $mail = new ReplyToCustomer($conversation, collect([$reply]), ['Message-ID' => 'id@example.com'], $mailbox, 'Subject');
        $mail->build();

        $message = new \Swift_Message('Subject');
        $message->setFrom(self::HOST, 'Host');
        foreach ($mail->callbacks as $callback) {
            $callback($message);
        }

        return array_keys($message->getFrom())[0];
    }

    // Fails when the call in build() is put back to trim($thread->from ?? '').
    public function testBuildSendsFromTheAliasOfTheFirstEmail()
    {
        $this->assertSame('a@example.com', $this->sentFrom(
            $this->mailbox(), '', $this->firstEmail(['a@example.com'])
        ));
    }

    public function testBuildWithoutFromAndWithoutAliasMatchKeepsTheHostAddress()
    {
        $this->assertSame(self::HOST, $this->sentFrom(
            $this->mailbox(), null, $this->firstEmail(['x@example.com'])
        ));
    }

    // The agent picked the mailbox address in the form (stored as the mailbox address).
    public function testBuildAgentPickedTheMailboxAddressFromStaysTheMailboxAddress()
    {
        $this->assertSame(self::HOST, $this->sentFrom(
            $this->mailbox(), self::HOST, $this->firstEmail(['a@example.com'])
        ));
    }

    // A thread with no From after an earlier sent agent reply (a later form reply,
    // createUserThread, createExtended without From): no fallback to the alias.
    public function testBuildNoFromAfterAnEarlierAgentReplyStaysTheMailboxAddress()
    {
        $this->assertSame(self::HOST, $this->sentFrom(
            $this->mailbox(), null, $this->firstEmail(['a@example.com']), true
        ));
    }

    public function testBuildKeepsAnExplicitAlias()
    {
        $this->assertSame('b@example.com', $this->sentFrom(
            $this->mailbox(), 'b@example.com', $this->firstEmail(['a@example.com']), true
        ));
    }

    // The two lookups run when the caller passes nothing ($first_thread === false path).
    public function testResolveLoadsTheFirstThreadAndTheEarlierReplyCheckItself()
    {
        $conversation = $this->conversation($this->firstEmail(['a@example.com']), false);
        $reply = $this->agentReply();
        $reply->id = 20;
        $mail = new ReplyToCustomer($conversation, collect([$reply]), [], $this->mailbox(), 'Subject');
        $this->assertSame('a@example.com', $mail->resolveFromAlias($reply));

        $conversation = $this->conversation($this->firstEmail(['a@example.com']), true);
        $mail = new ReplyToCustomer($conversation, collect([$reply]), [], $this->mailbox(), 'Subject');
        $this->assertSame('', $mail->resolveFromAlias($reply));
        $this->assertSame([
            ['type', Thread::TYPE_MESSAGE],
            ['state', Thread::STATE_PUBLISHED],
            ['id', '<', 20],
        ], array_slice($conversation->relation->wheres, 0, 3));
    }
}
