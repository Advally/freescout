<?php

namespace App\Mail;

use Illuminate\Container\Container;
use Illuminate\Contracts\Mail\Mailer as MailerContract;
use Illuminate\Mail\Mailable;

// https://medium.com/@guysmilez/queuing-mailables-with-custom-headers-in-laravel-5-4-ab615f022f17
//abstract class AbstractMessage extends Mailable
class ReplyToCustomer extends Mailable
{
    /**
     * Conversation to send.
     *
     * @var [type]
     */
    public $conversation;

    /**
     * Threads to send.
     *
     * @var [type]
     */
    public $threads;

    /**
     * Custom headers.
     *
     * @var array
     */
    public $headers = [];

    /**
     * Mailbox.
     *
     * @var array
     */
    public $mailbox;

    /**
     * Subject.
     */
    public $subject;

    /**
     * Number of threads.
     */
    public $threads_count;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct($conversation, $threads, $headers, $mailbox, $subject, $threads_count = 1)
    {
        $this->conversation = $conversation;
        $this->threads = $threads;
        $this->headers = $headers;
        $this->mailbox = $mailbox;
        $this->subject = $subject;
        $this->threads_count = $threads_count;
    }

    /**
     * The alias to send From, one rule for every reply:
     * 1. the thread's own From when set (the mailbox address stays the mailbox address);
     * 2. else the From of the newest earlier sent agent reply, when it is still one of the
     *    mailbox's own aliases (same list and setting as rule 3; else no From) (a reply made without a From
     *    leaves from the address the conversation already used);
     * 3. else, when there is no earlier sent agent reply, the mailbox alias the first
     *    customer email was sent to (respects "Allow to reply from aliases").
     * build() saves a non-empty result on the thread, so rule 2 finds it next time.
     *
     * @param \App\Thread $thread
     * @param \App\Thread|false|null $first_thread Loaded when omitted.
     * @param \App\Thread|false|null $earlier_reply Newest earlier sent agent reply:
     *        null for none, loaded when omitted (false).
     */
    public function resolveFromAlias($thread, $first_thread = false, $earlier_reply = false)
    {
        $from_alias = trim($thread->from ?? '');
        if ($from_alias === '') {
            if ($earlier_reply === false) {
                $earlier_reply = $this->earlierAgentReply($thread);
            }
            if ($earlier_reply) {
                // Only an alias the mailbox still lets replies leave from; anything else is no From.
                $from_alias = $this->mailbox->ownAlias($earlier_reply->from);
            } else {
                if ($first_thread === false) {
                    $first_thread = $this->conversation->threads()
                        ->orderBy('created_at', 'asc')->orderBy('id', 'asc')->first();
                }
                $from_alias = $this->mailbox->aliasOfFirstEmail($first_thread);
            }
        }

        // The mailbox address itself leaves From as it is.
        return $from_alias == $this->mailbox->email ? '' : $from_alias;
    }

    /**
     * The newest sent agent reply before this thread, or null.
     */
    protected function earlierAgentReply($thread)
    {
        $query = $this->conversation->threads()
            ->where('type', \App\Thread::TYPE_MESSAGE)
            ->where('state', \App\Thread::STATE_PUBLISHED);
        if ($thread->id) {
            $query->where('id', '<', $thread->id);
        }

        return $query->orderBy('id', 'desc')->first();
    }

    /**
     * Save the alias this reply goes out from on the reply itself (without touching
     * updated_at), so that every later send reads it instead of choosing again.
     */
    protected function saveFromAlias($thread, $from_alias)
    {
        $thread->from = $from_alias;
        if ($thread->id) {
            \DB::table('threads')->where('id', $thread->id)->update(['from' => $from_alias]);
        }
    }

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        \MailHelper::prepareMailable($this);

        $thread = $this->threads->first();
        $from_alias = $this->resolveFromAlias($thread);
        if ($from_alias !== '' && trim($thread->from ?? '') === '') {
            $this->saveFromAlias($thread, $from_alias);
        }

        // Set Message-ID
        // Settings via $this->addCustomHeaders does not work
        $new_headers = $this->headers;
        if (!empty($new_headers) || $from_alias) {
            $mailbox = $this->mailbox;
            $this->withSwiftMessage(function ($swiftmessage) use ($new_headers, $from_alias, $mailbox, $thread) {
                \MailHelper::$smtp_mime_message = '';

                $headers = null;

                if (!empty($new_headers)) {
                    if (!empty($new_headers['Message-ID'])) {
                        $swiftmessage->setId($new_headers['Message-ID']);
                    }
                    $headers = $swiftmessage->getHeaders();
                    foreach ($new_headers as $header => $value) {
                        if ($header != 'Message-ID') {
                            $headers->addTextHeader($header, $value);
                        }
                    }
                }
                if (!empty($from_alias)) {
                    $aliases = $mailbox->getAliases();

                    // Make sure that the From contains a mailbox alias,
                    // as user thread may have From specified when a user
                    // replies to an email notification.
                    if (array_key_exists($from_alias, $aliases)) {

                        $from_alias_name = $aliases[$from_alias] ?? '';

                        // Take into account mailbox From Name setting.
                        $mailbox_mail_from = $mailbox->getMailFrom($thread->created_by_user, $thread->conversation);
                        if ($mailbox_mail_from['name'] == $mailbox->name && $from_alias_name) {
                            // Use name from alias.
                        } else {
                            // User name or custom.
                            $from_alias_name = $mailbox_mail_from['name'];
                        }

                        if (!$headers) {
                            $headers = $swiftmessage->getHeaders();
                        }

                        $swift_from = $headers->get('From');

                        if ($from_alias_name) {
                            $swift_from->setNameAddresses([
                                $from_alias => $from_alias_name,
                            ]);
                        } else {
                            $swift_from->setAddresses([
                                $from_alias,
                            ]);
                        }
                    }
                }

                \Eventy::action('email.reply_to_customer.swiftmessage', $swiftmessage, $from_alias, $thread, $mailbox);

                if ($mailbox->imap_sent_folder) {
                    \MailHelper::$smtp_mime_message = $swiftmessage->toString();
                }

                return $swiftmessage;
            });
        }

        $template_html = \Eventy::filter('email.reply_to_customer.template_name_html', 'emails/customer/reply_fancy');
        $template_text = \Eventy::filter('email.reply_to_customer.template_name_text', 'emails/customer/reply_fancy_text');

        // from($this->from) Sets only email, name stays empty.
        // So we set from in Mail::setMailDriver
        $message = $this->subject($this->subject)
                    ->view($template_html)
                    ->text($template_text);

        if ($thread->has_attachments) {
            foreach ($thread->attachments as $attachment) {
                if ($attachment->fileExists()) {
                    $message->attach($attachment->getLocalFilePath());
                } else {
                    \Log::error('[ReplyToCustomer] Thread: '.$thread->id.'. Attachment file not find on disk: '.$attachment->getLocalFilePath());
                }
            }
        }

        return $message;
    }

    /*
     * Send the message using the given mailer.
     *
     * @param  \Illuminate\Contracts\Mail\Mailer  $mailer
     * @return void
     */
    // public function send(MailerContract $mailer)
    // {
    //     Container::getInstance()->call([$this, 'build']);

    //     $mailer->send($this->buildView(), $this->buildViewData(), function ($message) {
    //         $this->buildFrom($message)
    //              ->buildRecipients($message)
    //              ->buildSubject($message)
    //              ->buildAttachments($message)
    //              ->addCustomHeaders($message) // This is new!
    //              ->runCallbacks($message);
    //     });
    // }

    /*
     * Add custom headers to the message.
     *
     * @param \Illuminate\Mail\Message $message
     * @return $this
     */
    // protected function addCustomHeaders($message)
    // {
    //     $swift = $message->getSwiftMessage();
    //     $headers = $swift->getHeaders();

    //     // By some reason $this->headers are empty here
    //     foreach ($this->headers as $header => $value) {
    //         $headers->addTextHeader($header, $value);
    //     }
    //     return $this;
    // }
}
