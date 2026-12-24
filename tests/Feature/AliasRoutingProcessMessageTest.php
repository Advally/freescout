<?php

namespace Tests\Feature;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use App\User;
use Tests\FakeImapMessage;
use Tests\TestCase;

/**
 * IT 6286: database-backed tests that drive FetchEmails::processMessage and its extra-copy loop.
 * Placeholder addresses only (example.com). Each scenario checks where a message lands and how
 * many copies exist, and the mail the help desk would send.
 */
class AliasRoutingProcessMessageTest extends TestCase
{
    protected $host;
    protected $a;
    protected $b;
    protected $other;
    protected $agent;
    protected $seq = 0;
    protected $all = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.driver' => 'array']);
        \DB::beginTransaction();
        \App\Misc\AliasRouter::flushCache();

        $this->host = $this->makeMailbox('host-'.uniqid().'@example.com', null, true);
        $this->a = $this->makeMailbox('a-'.uniqid().'@example.com', $this->host->email);
        $this->b = $this->makeMailbox('b-'.uniqid().'@example.com', $this->host->email);
        $this->other = $this->makeMailbox('other-'.uniqid().'@example.com', null, true);
        $this->agent = new User();
        $this->agent->first_name = 'Agent';
        $this->agent->last_name = 'Test';
        $this->agent->email = 'agent-'.uniqid().'@example.com';
        $this->agent->password = 'x';
        $this->agent->role = User::ROLE_ADMIN;
        $this->agent->status = User::STATUS_ACTIVE;
        $this->agent->save();
        foreach ([$this->host, $this->a, $this->b, $this->other] as $mailbox) {
            $mailbox->users()->sync([$this->agent->id]);
        }
        // Only mailboxes that poll are in the list FetchEmails hands to processMessage.
        $this->all = [$this->host, $this->other];
    }

    protected function tearDown(): void
    {
        \DB::rollBack();
        \App\Misc\AliasRouter::flushCache();
        parent::tearDown();
    }

    protected function makeMailbox($email, $alias_host, $polls = false)
    {
        $mailbox = new Mailbox();
        $mailbox->name = $email;
        $mailbox->email = $email;
        if ($polls) {
            $mailbox->in_protocol = Mailbox::IN_PROTOCOL_IMAP;
            $mailbox->in_server = 'imap.example.com';
            $mailbox->in_port = 993;
            $mailbox->in_username = 'user';
            $mailbox->in_password = 'secret';
        }
        if ($alias_host) {
            $mailbox->meta = ['alias_host' => $alias_host];
        }
        $mailbox->save();

        return $mailbox;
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

    /**
     * Run one message the way a fetch does: processMessage on the polled mailbox, then the extra copies.
     */
    protected function fetch($message, $polled = null)
    {
        $command = $this->command();
        $polled = $polled ?: $this->host;
        $command->processMessage($message, $message->messageId, $polled, $this->all);
        $guard = 0;
        while ($command->extra_import && $guard++ < 20) {
            $item = array_shift($command->extra_import);
            $command->processMessage($item['message'], $item['message_id'], $item['mailbox'], [], true);
        }

        return $command;
    }

    /** A customer message; $to and $cc are address lists. */
    protected function msg($from, array $to, array $cc = [], $in_reply_to = null, $delivered_to = null, $subject = 'Question', $references = null)
    {
        $this->seq++;

        return new FakeImapMessage([
            'messageId' => 'm'.$this->seq.'-'.uniqid().'@example.org',
            'from'      => $from,
            'to'        => $to,
            'cc'        => $cc,
            'inReplyTo' => $in_reply_to,
            'references' => $references,
            'header'    => ($delivered_to ? 'Delivered-To: '.$delivered_to."\r\n" : '').'Message-ID: <x>'."\r\n",
            'subject'   => $subject,
        ]);
    }

    protected function conversationsIn($mailbox)
    {
        return Conversation::where('mailbox_id', $mailbox->id)->count();
    }

    protected function threadsIn($mailbox, $type = null)
    {
        $q = Thread::whereHas('conversation', function ($q) use ($mailbox) {
            $q->where('mailbox_id', $mailbox->id);
        });
        if ($type) {
            $q->where('type', $type);
        }

        return $q->count();
    }

    /** Message-ID of the customer thread stored in $mailbox that began as $message. */
    protected function firstThread($mailbox)
    {
        return Thread::whereHas('conversation', function ($q) use ($mailbox) {
            $q->where('mailbox_id', $mailbox->id);
        })->orderBy('id')->first();
    }

    protected function sentMails()
    {
        $transport = app('swift.transport')->driver();

        return method_exists($transport, 'messages') ? count($transport->messages()) : -1;
    }

    // ---- first contact ----

    public function testFirstMessageToTwoAliasesLandsInBothOnce()
    {
        $this->fetch($this->msg('cust@example.org', [$this->a->email, $this->b->email]));
        $this->assertSame(1, $this->conversationsIn($this->a));
        $this->assertSame(1, $this->conversationsIn($this->b));
        $this->assertSame(0, $this->conversationsIn($this->host));
        $this->assertSame(1, $this->threadsIn($this->a));
        $this->assertSame(1, $this->threadsIn($this->b));
    }

    // ---- (a) an agent's reply is never copied; nobody is emailed twice ----

    public function testAnAgentReplyNamingTwoAliasesIsNeverCopied()
    {
        $this->fetch($this->msg('cust@example.org', [$this->a->email]));
        $first = $this->firstThread($this->a);
        $this->assertNotNull($first);
        $before = $this->sentMails();

        $reply = $this->msg($this->agent->email, [$this->a->email], [$this->b->email],
            'notify-'.$first->id.'-'.$this->agent->id.'-0123456789abcdef@example.com');
        $command = $this->fetch($reply);

        $this->assertSame(1, $this->threadsIn($this->a, Thread::TYPE_MESSAGE), 'one agent thread, not two');
        $this->assertSame(0, $this->conversationsIn($this->b), 'no copy of an agent reply');
        $this->assertSame(0, $this->threadsIn($this->b));
        $this->assertSame([], $command->extra_import);
        // At most one email went out for the agent reply (the customer's), as today; never two.
        if ($before >= 0) {
            $this->assertLessThanOrEqual(1, $this->sentMails() - $before);
        }
    }

    // ---- (b) a customer reply that names another alias gets that alias a copy, compared by id ----

    public function testReplyToAWithCcBGivesBACopyAndAOnlyOnce()
    {
        $this->fetch($this->msg('cust@example.org', [$this->a->email]));
        $first = $this->firstThread($this->a);

        $this->fetch($this->msg('cust@example.org', [$this->a->email], [$this->b->email], $first->message_id));

        $this->assertSame(2, $this->threadsIn($this->a), 'A holds the first message and the reply once each');
        $this->assertSame(1, $this->threadsIn($this->b), 'B got the reply');
    }

    public function testReplyAllAfterAMessageToBothGivesEachMailboxOneCopy()
    {
        $this->fetch($this->msg('cust@example.org', [$this->a->email, $this->b->email]));
        $first = $this->firstThread($this->a);
        $this->assertSame(1, $this->threadsIn($this->b));

        $this->fetch($this->msg('cust@example.org', [$this->a->email, $this->b->email], [], $first->message_id));

        $this->assertSame(2, $this->threadsIn($this->a));
        $this->assertSame(2, $this->threadsIn($this->b));
    }

    public function testHostConversationReplyCcAliasGivesTheAliasACopy()
    {
        // First message to the host alone: lands in the host mailbox.
        $this->fetch($this->msg('cust@example.org', [$this->host->email]));
        $first = $this->firstThread($this->host);
        $this->assertNotNull($first);

        $this->fetch($this->msg('cust@example.org', [$this->host->email], [$this->a->email], $first->message_id));

        $this->assertSame(1, $this->threadsIn($this->a), 'A got a copy');
        $this->assertSame(2, $this->threadsIn($this->host), 'the host got the reply once');
    }

    public function testReplyAfterTheConversationMovedStillCopiesTheOtherAlias()
    {
        $this->fetch($this->msg('cust@example.org', [$this->a->email, $this->b->email]));
        $first = $this->firstThread($this->a);
        // Support moves A's conversation to an unrelated mailbox.
        $conversation = $first->conversation;
        $conversation->mailbox_id = $this->other->id;
        $conversation->save();

        $this->fetch($this->msg('cust@example.org', [$this->a->email, $this->b->email], [], $first->message_id));

        $this->assertSame(2, $this->threadsIn($this->b), 'B still gets the reply copy');
    }

    // ---- routing source and the copy queue ----

    public function testABccWhoseDeliveredToNamesTheAliasLandsInTheAlias()
    {
        $this->fetch($this->msg('cust@example.org', ['list@example.org'], [], null, $this->a->email));
        $this->assertSame(1, $this->conversationsIn($this->a));
        $this->assertSame(0, $this->conversationsIn($this->host));
    }

    public function testAnAliasThatAlsoPollsItselfIsQueuedOnce()
    {
        // A is flagged but still has its own mailbox settings, so the stock loop would queue it too.
        $this->a->in_protocol = Mailbox::IN_PROTOCOL_IMAP;
        $this->a->in_server = 'imap.example.com';
        $this->a->in_port = 993;
        $this->a->in_username = 'user';
        $this->a->in_password = 'secret';
        $this->a->save();
        \App\Misc\AliasRouter::flushCache();
        $this->all[] = $this->a;

        $message = $this->msg('cust@example.org', [$this->b->email, $this->a->email]);
        $command = $this->command();
        $command->processMessage($message, $message->messageId, $this->host, $this->all);
        $queued = array_map(function ($item) {
            return $item['mailbox']->id;
        }, $command->extra_import);
        $this->assertSame([$this->a->id], $queued, 'A is queued once');
    }

    // ---- (c) a reply goes to the thread whose mailbox it was addressed to ----

    public function testReplyAddressedOnlyToBLandsInB()
    {
        $this->fetch($this->msg('cust@example.org', [$this->a->email, $this->b->email]));
        $first = $this->firstThread($this->a);
        $this->assertSame(1, $this->threadsIn($this->b));

        $this->fetch($this->msg('cust@example.org', [$this->b->email], [], $first->message_id));

        $this->assertSame(1, $this->threadsIn($this->a), 'A is untouched');
        $this->assertSame(2, $this->threadsIn($this->b), 'the reply landed in B');
    }

    public function testReplyToB_AnsweringBsOwnAgentLandsInB()
    {
        $this->fetch($this->msg('cust@example.org', [$this->a->email, $this->b->email]));
        $a_first = $this->firstThread($this->a);
        $b_first = $this->firstThread($this->b);
        // B's own agent answered; the customer replies to B, referencing B's agent message and the original.
        $agent_thread = new Thread();
        $agent_thread->conversation_id = $b_first->conversation_id;
        $agent_thread->type = Thread::TYPE_MESSAGE;
        $agent_thread->state = Thread::STATE_PUBLISHED;
        $agent_thread->status = Thread::STATUS_ACTIVE;
        $agent_thread->source_via = Thread::PERSON_USER;
        $agent_thread->source_type = Thread::SOURCE_TYPE_EMAIL;
        $agent_thread->created_by_user_id = $this->agent->id;
        $agent_thread->user_id = $this->agent->id;
        $agent_thread->body = 'answer';
        $agent_thread->message_id = 'agent-answer-'.uniqid().'@example.com';
        $agent_thread->save();

        // References lists the original message first, as a mail client does.
        $this->fetch($this->msg('cust@example.org', [$this->b->email], [], null, null, 'Re: Question',
            '<'.$a_first->message_id.'> <'.$agent_thread->message_id.'>'));

        $this->assertSame(1, $this->threadsIn($this->a), 'A is untouched');
        $this->assertSame(3, $this->threadsIn($this->b), 'B holds the copy, its agent answer and the reply');
    }

    // ---- thread lookup: a message whose In-Reply-To names a thread held by an alias follows that thread ----

    public function testReplyToTheHostAddressFollowsTheThreadHeldByAnAlias()
    {
        $this->fetch($this->msg('cust@example.org', [$this->a->email]));
        $first = $this->firstThread($this->a);
        $this->assertNotNull($first);

        // The customer answers, but addresses the host mailbox; the thread is in A.
        $this->fetch($this->msg('cust@example.org', [$this->host->email], [], $first->message_id, null, 'Re: Question'));

        $this->assertSame(2, $this->threadsIn($this->a), 'the reply joined the thread in A');
        $this->assertSame(0, $this->conversationsIn($this->host), 'no new conversation in the host');
        $this->assertSame(1, $this->conversationsIn($this->a), 'A still has one conversation');
    }

    public function testABounceNamingAnAgentReplyHeldByAnAliasLandsInThatAlias()
    {
        $this->fetch($this->msg('cust@example.org', [$this->a->email]));
        $first = $this->firstThread($this->a);
        $this->fetch($this->msg($this->agent->email, [$this->a->email], [],
            'notify-'.$first->id.'-'.$this->agent->id.'-0123456789abcdef@example.com', null, 'Re: Question'));
        $reply = Thread::where('type', Thread::TYPE_MESSAGE)->orderBy('id', 'desc')->first();
        $this->assertNotNull($reply, 'the agent reply is stored');
        $this->assertNotEmpty($reply->message_id);
        $conversations_in_a = $this->conversationsIn($this->a);

        // The bounce arrives at the host address and references the agent reply held by A.
        $this->fetch($this->msg('mailer-daemon@example.org', [$this->host->email], [], $reply->message_id, null,
            'Undelivered Mail Returned to Sender', '<'.$reply->message_id.'>'));

        $this->assertSame($conversations_in_a + 1, $this->conversationsIn($this->a), 'the bounce is a new conversation in A');
        $this->assertSame(0, $this->conversationsIn($this->host), 'nothing in the host');
    }
}
