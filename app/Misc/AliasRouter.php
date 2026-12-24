<?php

namespace App\Misc;

use App\Email;
use App\Mailbox;
use App\Thread;

/**
 * IT 6286: routes a message fetched through a host mailbox to the help-desk
 * mailbox of the alias it was sent to.
 *
 * An alias mailbox carries meta.alias_host = the host's email address. With no
 * such row for the fetching mailbox, filter() returns the mailbox it was
 * given, untouched (flag absent = today's behaviour).
 *
 * Addresses the message names, in priority order: the topmost Delivered-To (the line our own
 * mail server added; the host's own address there does not count), then To, then Cc.
 * X-Original-To is not read. Mailbox chosen, first match wins:
 *   a. a mailbox the message is addressed to (an alias row, or the host named in To or Cc) that
 *      already holds a thread the message references (In-Reply-To, References, and the
 *      per-mailbox generated ids FetchEmails checks);
 *   b. the first alias row the message is addressed to;
 *   c. the mailbox of a referenced thread, when it is the host or one of its alias rows;
 *   d. the host's own mailbox.
 * Every other alias row the message names is returned by takeExtras(): FetchEmails queues one
 * extra copy for each, compared by mailbox id, for CUSTOMER messages only. A support agent's
 * reply never gets copies, so nobody is emailed twice.
 */
class AliasRouter
{
    /** Alias rows per host email, loaded once per process. */
    protected static $alias_cache = null;

    /** Other alias rows named by the message just routed. */
    protected static $extras = [];

    public static function takeExtras()
    {
        $extras = self::$extras;
        self::$extras = [];

        return $extras;
    }

    public static function flushCache()
    {
        self::$alias_cache = null;
    }

    /**
     * Eventy filter 'fetch_emails.mailbox_for_message'.
     *
     * @param callable|string|null $header     raw header text, or a closure returning it
     * @param callable|array|null  $recipients To and Cc addresses, or a closure returning them
     */
    public static function filter($mailbox, $message, $header = null, $recipients = null)
    {
        self::$extras = [];
        $aliases = self::aliasesForHost($mailbox);
        if (!$aliases) {
            return $mailbox;
        }

        $header = is_callable($header) ? $header() : (string)$header;
        $recipients = is_callable($recipients) ? $recipients() : (array)$recipients;

        $host_email = strtolower(trim((string)Email::sanitizeEmail($mailbox->email)));
        $delivered = array_values(array_filter(
            self::headerAddresses($header, ['Delivered-To'], true),
            function ($address) use ($host_email) {
                return strtolower($address) !== $host_email;
            }
        ));
        $candidates = array_merge($delivered, $recipients);

        $chosen = self::resolve($mailbox, $aliases, $candidates, self::threadMailboxes($message, $mailbox, $aliases));
        self::$extras = self::otherAliases($chosen, $aliases, $candidates);

        return $chosen;
    }

    /**
     * Alias rows named by the candidates other than the chosen mailbox, each once. Compared by id.
     */
    public static function otherAliases($chosen, array $aliases, array $candidates)
    {
        $out = [];
        foreach ($candidates as $address) {
            $address = strtolower(trim((string)$address));
            if ($address !== '' && isset($aliases[$address]) && self::key($aliases[$address]) !== self::key($chosen)) {
                $out[self::key($aliases[$address])] = $aliases[$address];
            }
        }

        return array_values($out);
    }

    /**
     * Pure routing decision.
     *
     * @param Mailbox      $host            the mailbox being fetched
     * @param array        $aliases         lowercase alias email => Mailbox
     * @param array        $candidates      addresses in priority order (Delivered-To, To, Cc)
     * @param array|Mailbox|null $thread_mailboxes mailboxes of existing threads this message references
     */
    public static function resolve($host, array $aliases, array $candidates, $thread_mailboxes = null)
    {
        if (!$aliases) {
            return $host;
        }
        $threads = [];
        foreach (is_array($thread_mailboxes) ? $thread_mailboxes : array_filter([$thread_mailboxes]) as $thread_mailbox) {
            if (self::belongsToHost($host, $aliases, $thread_mailbox)) {
                $threads[self::key($thread_mailbox)] = $thread_mailbox;
            }
        }

        // The mailboxes the message is addressed to, in order.
        $addressed = [];
        $first_alias = null;
        $host_email = strtolower(trim((string)$host->email));
        foreach ($candidates as $address) {
            $address = strtolower(trim((string)$address));
            if ($address === '') {
                continue;
            }
            if (isset($aliases[$address])) {
                $addressed[self::key($aliases[$address])] = $aliases[$address];
                $first_alias = $first_alias ?: $aliases[$address];
            } elseif ($address === $host_email) {
                $addressed[self::key($host)] = $host;
            }
        }

        // a. a referenced thread sits in a mailbox the message is addressed to.
        foreach ($addressed as $key => $box) {
            if (isset($threads[$key])) {
                return $threads[$key];
            }
        }
        // b. the first alias row it names.
        if ($first_alias) {
            return $first_alias;
        }
        // c. a referenced thread in the host or one of its alias rows.
        if ($threads) {
            return reset($threads);
        }

        return $host;
    }

    /**
     * Mailboxes of the threads the message replies to, in reference order: the referenced ids,
     * then the per-mailbox generated ids FetchEmails also checks for the host and each alias row.
     */
    protected static function threadMailboxes($message, $host, array $aliases)
    {
        $ids = self::referencedIds($message);
        if (!$ids) {
            return [];
        }
        $boxes = [$host];
        foreach ($aliases as $row) {
            $boxes[] = $row;
        }
        $all = $ids;
        foreach ($ids as $id) {
            foreach ($boxes as $box) {
                $all[] = \MailHelper::generateMessageId($id, $box->id.$id);
            }
        }
        $threads = Thread::whereIn('message_id', array_values(array_unique($all)))->get()->keyBy('message_id');
        $out = [];
        foreach (array_values(array_unique($all)) as $id) {
            $thread = $threads->get($id);
            if ($thread && $thread->conversation) {
                $mailbox = Mailbox::find($thread->conversation->mailbox_id);
                if ($mailbox) {
                    $out[self::key($mailbox)] = $mailbox;
                }
            }
        }

        return array_values($out);
    }

    /**
     * A thread's mailbox counts only when it is the host or one of the host's alias rows.
     */
    protected static function belongsToHost($host, array $aliases, $mailbox)
    {
        $email = strtolower(trim((string)$mailbox->email));
        if ($email === strtolower(trim((string)$host->email))) {
            return true;
        }
        foreach ($aliases as $address => $row) {
            if (self::key($row) === self::key($mailbox) || strtolower($address) === $email) {
                return true;
            }
        }

        return false;
    }

    /** Identity of a mailbox: its id, never the object. */
    protected static function key($mailbox)
    {
        return isset($mailbox->id) ? 'id'.$mailbox->id : 'o'.spl_object_id($mailbox);
    }

    /**
     * Addresses from the named headers, in the order they appear. With $first_only,
     * only the first (topmost) occurrence of each name is read: the topmost line is
     * the one our own server added, lines below it can come from the sender.
     */
    public static function headerAddresses($raw_header, array $names, $first_only = false)
    {
        $seen = [];
        $out = [];
        $raw_header = preg_replace('/\r?\n[ \t]+/', ' ', (string)$raw_header);
        foreach (preg_split('/\r?\n/', $raw_header) as $line) {
            foreach ($names as $name) {
                if (stripos($line, $name.':') === 0) {
                    if ($first_only) {
                        if (isset($seen[strtolower($name)])) {
                            continue;
                        }
                        $seen[strtolower($name)] = true;
                    }
                    $value = substr($line, strlen($name) + 1);
                    if (preg_match_all('/[A-Z0-9._%+\-\']+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $value, $m)) {
                        foreach ($m[0] as $address) {
                            $out[] = strtolower($address);
                        }
                    }
                }
            }
        }

        return $out;
    }

    protected static function referencedIds($message)
    {
        $ids = [];
        try {
            $in_reply_to = trim($message->getInReplyTo() ?? '', '<>');
            if ($in_reply_to) {
                $ids[] = $in_reply_to;
            }
            $references = $message->getReferences();
            if ($references && !is_array($references)) {
                $references = array_filter(preg_split('/[, <>]/', (string)$references));
            }
            foreach ((array)$references as $reference) {
                if (trim($reference) !== '') {
                    $ids[] = trim($reference);
                }
            }
        } catch (\Throwable $e) {
        }

        return array_values(array_unique($ids));
    }

    protected static function aliasesForHost($host)
    {
        if (self::$alias_cache === null) {
            $cache = [];
            foreach (Mailbox::all() as $row) {
                $alias_host = is_array($row->meta) ? ($row->meta['alias_host'] ?? null) : null;
                if ($alias_host) {
                    $cache[strtolower($alias_host)][strtolower(Email::sanitizeEmail($row->email))] = $row;
                }
            }
            // Assigned last: a failed query leaves the cache empty so the next message tries again.
            self::$alias_cache = $cache;
        }

        return self::$alias_cache[strtolower(Email::sanitizeEmail($host->email))] ?? [];
    }
}
