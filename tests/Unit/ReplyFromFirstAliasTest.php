<?php

namespace Tests\Unit;

use App\Conversation;
use App\Http\Controllers\ConversationsController;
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

        return $mail->resolveFromAlias($reply, $first_thread, null);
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
    protected function conversation($first_thread, $earlier_reply)
    {
        $relation = new class($first_thread, $earlier_reply) {
            public $wheres = [];
            protected $first;
            protected $earlier;

            public function __construct($first, $earlier)
            {
                $this->first = $first;
                $this->earlier = $earlier;
            }

            public $order = [];

            public function orderBy($column)
            {
                $this->order[] = $column;

                return $this;
            }

            public function where(...$args)
            {
                $this->wheres[] = $args;

                return $this;
            }

            // The first-thread lookup orders by created_at; the earlier-reply lookup by id.
            public function first()
            {
                $first_lookup = in_array('created_at', $this->order);
                $this->order = [];

                return $first_lookup ? $this->first : $this->earlier;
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

    /** Run build() for $reply and return the From address of the message it would send. */
    protected function send(Mailbox $mailbox, Thread $reply, $first_thread, $earlier_reply = null)
    {
        $conversation = $this->conversation($first_thread, $earlier_reply);
        $reply->id = $reply->id ?: 20;
        $reply->has_attachments = false;
        $reply->setRelation('created_by_user', null);
        $reply->setRelation('conversation', $conversation);

        // The save is a database write; the in-memory $thread->from is what the next send reads here.
        $mail = new class($conversation, collect([$reply]), ['Message-ID' => 'id@example.com'], $mailbox, 'Subject') extends ReplyToCustomer {
            protected function saveFromAlias($thread, $from_alias)
            {
                $thread->from = $from_alias;
            }
        };
        $mail->build();

        $message = new \Swift_Message('Subject');
        $message->setFrom(self::HOST, 'Host');
        foreach ($mail->callbacks as $callback) {
            $callback($message);
        }

        return array_keys($message->getFrom())[0];
    }

    protected function sentFrom(Mailbox $mailbox, $from, $first_thread, $earlier_reply = null)
    {
        return $this->send($mailbox, $this->agentReply($from), $first_thread, $earlier_reply);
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
            $this->mailbox(), null, $this->firstEmail(['a@example.com']), $this->agentReply()
        ));
    }

    public function testBuildKeepsAnExplicitAlias()
    {
        $this->assertSame('b@example.com', $this->sentFrom(
            $this->mailbox(), 'b@example.com', $this->firstEmail(['a@example.com']), $this->agentReply()
        ));
    }

    // The two lookups run when the caller passes nothing.
    public function testResolveLoadsTheFirstThreadAndTheEarlierReplyCheckItself()
    {
        $reply = $this->agentReply();
        $reply->id = 20;

        $conversation = $this->conversation($this->firstEmail(['a@example.com']), null);
        $mail = new ReplyToCustomer($conversation, collect([$reply]), [], $this->mailbox(), 'Subject');
        $this->assertSame('a@example.com', $mail->resolveFromAlias($reply));

        $conversation = $this->conversation($this->firstEmail(['a@example.com']), $this->agentReply());
        $mail = new ReplyToCustomer($conversation, collect([$reply]), [], $this->mailbox(), 'Subject');
        $this->assertSame('', $mail->resolveFromAlias($reply));
        $this->assertSame([
            ['type', Thread::TYPE_MESSAGE],
            ['state', Thread::STATE_PUBLISHED],
            ['id', '<', 20],
        ], array_slice($conversation->relation->wheres, 0, 3));
    }

    // Vesper round 3, Must fix 1. Two replies made without a From (the API) leave from the
    // same address: the first saves the alias on the reply, the second reads it.
    public function testTwoRepliesWithoutFromLeaveFromTheSameAlias()
    {
        $first = $this->firstEmail(['a@example.com']);
        $r1 = $this->agentReply(null);
        $this->assertSame('a@example.com', $this->send($this->mailbox(), $r1, $first));
        $this->assertSame('a@example.com', $r1->from, 'the alias is saved on the reply');

        $r2 = $this->agentReply(null);
        $r2->id = 21;
        $this->assertSame('a@example.com', $this->send($this->mailbox(), $r2, $first, $r1));
    }

    // Then a reply through the web form after the API one. The form presets the alias saved
    // on the newest sent reply and posts it; and an API reply after that form reply follows it.
    public function testWebFormReplyAfterAnApiReplyLeavesFromTheSameAlias()
    {
        $first = $this->firstEmail(['a@example.com']);
        $r1 = $this->agentReply(null);
        $this->assertSame('a@example.com', $this->send($this->mailbox(), $r1, $first));

        $posted = ConversationsController::fromToStore($r1->from, true, false, self::HOST);
        $r2 = $this->agentReply($posted);
        $r2->id = 21;
        $this->assertSame('a@example.com', $this->send($this->mailbox(), $r2, $first, $r1));

        $r3 = $this->agentReply(null);
        $r3->id = 22;
        $this->assertSame('a@example.com', $this->send($this->mailbox(), $r3, $first, $r2));
    }

    // An API reply with no From after a form reply that picked the mailbox address stays there.
    public function testReplyAfterAFormPickOfTheMailboxAddressStaysTheMailboxAddress()
    {
        $r1 = $this->agentReply(ConversationsController::fromToStore('', true, false, self::HOST));
        $r2 = $this->agentReply(null);
        $r2->id = 21;
        $this->assertSame(self::HOST, $this->send($this->mailbox(), $r2, $this->firstEmail(['a@example.com']), $r1));
    }

    // Vesper round 2, Must fix 2: the form's save decision. Fails with the mailbox-address branch removed.
    public function testFormSaveStoresThePick()
    {
        $this->assertSame('b@example.com', ConversationsController::fromToStore('b@example.com', true, false, self::HOST));
        $this->assertSame(self::HOST, ConversationsController::fromToStore('', true, false, self::HOST));
        $this->assertNull(ConversationsController::fromToStore('', false, false, self::HOST));
        $this->assertNull(ConversationsController::fromToStore('', true, true, self::HOST));
    }

    // Vesper round 4, Must fix 1 (a): "Allow to reply from aliases" switched off after an aliased R1.
    public function testEarlierReplyAliasIgnoredWhenAliasesReplyIsOffAndNothingSaved()
    {
        $first = $this->firstEmail(['a@example.com']);
        $r1 = $this->agentReply(null);
        $this->assertSame('a@example.com', $this->send($this->mailbox(), $r1, $first));
        $this->assertSame('a@example.com', $r1->from);

        $r2 = $this->agentReply(null);
        $r2->id = 21;
        $this->assertSame(self::HOST, $this->send($this->mailbox('a@example.com,b@example.com', 0), $r2, $first, $r1));
        $this->assertNull($r2->from, 'nothing is saved');
    }

    // Vesper round 4, Must fix 1 (b): an earlier From that is not an alias (an agent's own address
    // from a notification reply, a removed alias, another mailbox's address).
    public function testEarlierReplyFromNotAnAliasGivesTheMailboxAddressAndSavesNothing()
    {
        $first = $this->firstEmail(['a@example.com']);
        foreach (['agent@example.net', 'c@example.com'] as $stale) {
            $r2 = $this->agentReply(null);
            $r2->id = 21;
            $this->assertSame(self::HOST, $this->send($this->mailbox(), $r2, $first, $this->agentReply($stale)));
            $this->assertNull($r2->from, "nothing is saved for $stale");
            $mail = new ReplyToCustomer($this->conversation($first, null), collect([$r2]), [], $this->mailbox(), 'Subject');
            $this->assertSame('', $mail->resolveFromAlias($r2, $first, $this->agentReply($stale)));
        }
    }

    // IT 6286, advally-prod port: the web form's own path. A POST like the reply form's is read the way
    // ConversationsController (send_reply, the "From (mailbox alias)" block) reads it, the result is stored
    // on the thread as the form stores it, and the thread goes through ReplyToCustomer::build().
    // The controller action itself needs a database, which this box does not have.
    protected function formSave($posted, $is_create = false)
    {
        $request = \Illuminate\Http\Request::create('/conversation/ajax', 'POST', $posted);
        $thread = $this->agentReply(null);
        $stored = ConversationsController::fromToStore(
            $request->from_alias,
            array_key_exists('from_alias', $request->all()),
            $is_create,
            self::HOST
        );
        if ($stored !== null) {
            $thread->from = $stored;
        }

        return $thread;
    }

    public function testWebFormControllerStillCallsFromToStoreWithTheRequest()
    {
        $source = file_get_contents(__DIR__.'/../../app/Http/Controllers/ConversationsController.php');
        $this->assertStringContainsString(
            "self::fromToStore(\$request->from_alias, array_key_exists('from_alias', \$request->all()), \$is_create, \$conversation->mailbox->email)",
            $source
        );
    }

    public function testWebFormAliasPickedGoesOutFromThatAlias()
    {
        $reply = $this->formSave(['action' => 'send_reply', 'from_alias' => 'b@example.com']);
        $this->assertSame('b@example.com', $reply->from);
        $first = $this->firstEmail(['a@example.com']);
        $this->assertSame('b@example.com', $this->send($this->mailbox(), $reply, $first));
        $this->assertSame('b@example.com', $reply->from);
    }

    public function testWebFormMailboxAddressPickedGoesOutFromTheMailboxAddress()
    {
        $reply = $this->formSave(['action' => 'send_reply', 'from_alias' => '']);
        $this->assertSame(self::HOST, $reply->from);
        $first = $this->firstEmail(['a@example.com']);
        $this->assertSame(self::HOST, $this->send($this->mailbox(), $reply, $first));
    }

    public function testWebFormWithoutASelectFallsBackToTheFirstEmailAlias()
    {
        $reply = $this->formSave(['action' => 'send_reply']);
        $this->assertNull($reply->from);
        $first = $this->firstEmail(['a@example.com']);
        $this->assertSame('a@example.com', $this->send($this->mailbox(), $reply, $first));
        $this->assertSame('a@example.com', $reply->from, 'saved at the first send');
    }

    public function testWebFormNonAliasNeverGoesOutAndNothingIsSavedByTheSend()
    {
        // The form stores what was posted (as on master); the send ignores an address that is not an alias.
        $reply = $this->formSave(['action' => 'send_reply', 'from_alias' => 'stranger@example.com']);
        $first = $this->firstEmail(['a@example.com']);
        $this->assertSame(self::HOST, $this->send($this->mailbox(), $reply, $first));
        $this->assertSame('stranger@example.com', $reply->from, 'send saved nothing over the form value');

        // No From posted and the first email went to a non-alias: the send saves nothing.
        $reply2 = $this->formSave(['action' => 'send_reply']);
        $first2 = $this->firstEmail(['stranger@example.com']);
        $this->assertSame(self::HOST, $this->send($this->mailbox(), $reply2, $first2));
        $this->assertNull($reply2->from);
    }
}
