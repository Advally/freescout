<?php

namespace Tests\Feature;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use App\User;
use Tests\FakeImapMessage;
use Tests\TestCase;

/**
 * IT 6286: what the import does today, with no alias row anywhere (every flag off).
 * These expectations pass on the base branch and on this one: the feature adds nothing for a
 * host without alias rows.
 */
class FetchEmailsStockImportTest extends TestCase
{
    protected $one;
    protected $two;
    protected $agent;
    protected $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.driver' => 'array']);
        \DB::beginTransaction();
        $this->one = $this->box('one-'.uniqid().'@example.com');
        $this->two = $this->box('two-'.uniqid().'@example.com');
        $this->agent = new User();
        $this->agent->first_name = 'Agent';
        $this->agent->last_name = 'Test';
        $this->agent->email = 'agent-'.uniqid().'@example.com';
        $this->agent->password = 'x';
        $this->agent->role = User::ROLE_ADMIN;
        $this->agent->status = User::STATUS_ACTIVE;
        $this->agent->save();
        $this->one->users()->sync([$this->agent->id]);
        $this->two->users()->sync([$this->agent->id]);
    }

    protected function tearDown(): void
    {
        \DB::rollBack();
        parent::tearDown();
    }

    protected function box($email)
    {
        $mailbox = new Mailbox();
        $mailbox->name = $email;
        $mailbox->email = $email;
        $mailbox->in_protocol = Mailbox::IN_PROTOCOL_IMAP;
        $mailbox->in_server = 'imap.example.com';
        $mailbox->in_port = 993;
        $mailbox->in_username = 'user';
        $mailbox->in_password = 'secret';
        $mailbox->save();

        return $mailbox;
    }

    protected function fetch($message, $polled)
    {
        $command = new \App\Console\Commands\FetchEmails();
        $ref = new \ReflectionProperty(\Illuminate\Console\Command::class, 'output');
        $ref->setAccessible(true);
        $ref->setValue($command, new \Illuminate\Console\OutputStyle(
            new \Symfony\Component\Console\Input\ArrayInput([]),
            new \Symfony\Component\Console\Output\BufferedOutput()
        ));
        $command->processMessage($message, $message->messageId, $polled, [$this->one, $this->two]);
        $guard = 0;
        while ($command->extra_import && $guard++ < 20) {
            $item = array_shift($command->extra_import);
            $command->processMessage($item['message'], $item['message_id'], $item['mailbox'], [], true);
        }
    }

    protected function msg($from, array $to, array $cc = [], $in_reply_to = null)
    {
        $this->seq++;

        return new FakeImapMessage([
            'messageId'  => 'stock'.$this->seq.'-'.uniqid().'@example.org',
            'from'       => $from,
            'to'         => $to,
            'cc'         => $cc,
            'inReplyTo'  => $in_reply_to,
            'references' => null,
            'header'     => "Message-ID: <x>\r\n",
            'subject'    => 'Question',
        ]);
    }

    protected function threads($mailbox, $type = null)
    {
        $q = Thread::whereHas('conversation', function ($q) use ($mailbox) {
            $q->where('mailbox_id', $mailbox->id);
        });
        if ($type) {
            $q->where('type', $type);
        }

        return $q->count();
    }

    public function testAMessageToOneMailboxLandsThereOnce()
    {
        $this->fetch($this->msg('cust@example.org', [$this->one->email]), $this->one);
        $this->assertSame([1, 0], [$this->threads($this->one), $this->threads($this->two)]);
    }

    public function testAMessageToTwoMailboxesGivesEachOneCopy()
    {
        $message = $this->msg('cust@example.org', [$this->one->email, $this->two->email]);
        $this->fetch($message, $this->one);
        $this->assertSame([1, 1], [$this->threads($this->one), $this->threads($this->two)]);
    }

    public function testACustomerReplyStaysInItsConversation()
    {
        $this->fetch($this->msg('cust@example.org', [$this->one->email]), $this->one);
        $first = Thread::whereHas('conversation', function ($q) {
            $q->where('mailbox_id', $this->one->id);
        })->first();
        $this->fetch($this->msg('cust@example.org', [$this->one->email], [], $first->message_id), $this->one);
        $this->assertSame(2, $this->threads($this->one));
        $this->assertSame(1, Conversation::where('mailbox_id', $this->one->id)->count());
    }

    public function testAnAgentReplyIsOneThread()
    {
        $this->fetch($this->msg('cust@example.org', [$this->one->email]), $this->one);
        $first = Thread::whereHas('conversation', function ($q) {
            $q->where('mailbox_id', $this->one->id);
        })->first();
        $reply = $this->msg($this->agent->email, [$this->one->email], [$this->two->email],
            'notify-'.$first->id.'-'.$this->agent->id.'-0123456789abcdef@example.com');
        $this->fetch($reply, $this->one);
        $this->assertSame(1, $this->threads($this->one, Thread::TYPE_MESSAGE));
        $this->assertSame(0, $this->threads($this->two));
    }

    public function testTheSameMessageFetchedTwiceIsImportedOnce()
    {
        $message = $this->msg('cust@example.org', [$this->one->email]);
        $this->fetch($message, $this->one);
        $this->fetch($message, $this->one);
        $this->assertSame(1, $this->threads($this->one));
    }
}
