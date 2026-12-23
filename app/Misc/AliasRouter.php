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
 * such row for the fetching mailbox, mailboxFor() returns the mailbox it was
 * given, untouched (flag absent = today's behaviour).
 *
 * Order, first match wins:
 *   a. an existing thread (In-Reply-To / References): keep that conversation's mailbox;
 *   b. the topmost Delivered-To, then To, Cc: the first address equal to an alias row of this host;
 *   c. no match: the host's own mailbox.
 * Any other alias row named by the message is returned by takeExtras() for the extra-copy import.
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
     */
    public static function filter($mailbox, $message)
    {
        self::$extras = [];
        $aliases = self::aliasesForHost($mailbox);
        if (!$aliases) {
            return $mailbox;
        }

        $header = '';
        try {
            $raw = $message->getHeader();
            $header = is_string($raw) ? $raw : (string)($raw->raw ?? '');
        } catch (\Throwable $e) {
            $header = '';
        }

        $candidates = self::headerAddresses($header, ['Delivered-To'], true);
        foreach (['getTo', 'getCc'] as $getter) {
            try {
                $attr = $message->$getter();
                $list = ($attr && is_object($attr) && method_exists($attr, 'get')) ? $attr->get() : (array)$attr;
                foreach ($list as $item) {
                    if (!empty($item->mail)) {
                        $candidates[] = Email::sanitizeEmail($item->mail);
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        $thread_mailbox = null;
        $ids = self::referencedIds($message);
        if ($ids) {
            $thread = Thread::whereIn('message_id', $ids)->first();
            if ($thread && $thread->conversation) {
                $thread_mailbox = Mailbox::find($thread->conversation->mailbox_id);
            }
        }

        $chosen = self::resolve($mailbox, $aliases, $candidates, $thread_mailbox);
        if (!$thread_mailbox) {
            self::$extras = self::otherAliases($chosen, $aliases, $candidates);
        }

        return $chosen;
    }

    /**
     * Alias rows named by the candidates other than the chosen mailbox, each once.
     */
    public static function otherAliases($chosen, array $aliases, array $candidates)
    {
        $out = [];
        foreach ($candidates as $address) {
            $address = strtolower(trim((string)$address));
            if ($address !== '' && isset($aliases[$address]) && $aliases[$address] !== $chosen) {
                $out[$address] = $aliases[$address];
            }
        }

        return array_values($out);
    }

    /**
     * Pure routing decision.
     *
     * @param Mailbox      $host           the mailbox being fetched
     * @param array        $aliases        lowercase alias email => Mailbox
     * @param array        $candidates     addresses in priority order (Delivered-To, X-Original-To, To, Cc)
     * @param Mailbox|null $thread_mailbox mailbox of an existing thread this message replies to
     */
    public static function resolve($host, array $aliases, array $candidates, $thread_mailbox = null)
    {
        if (!$aliases) {
            return $host;
        }
        if ($thread_mailbox && self::belongsToHost($host, $aliases, $thread_mailbox)) {
            return $thread_mailbox;
        }
        foreach ($candidates as $address) {
            $address = strtolower(trim((string)$address));
            if ($address !== '' && isset($aliases[$address])) {
                return $aliases[$address];
            }
        }

        return $host;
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
            if ($row === $mailbox || strtolower($address) === $email) {
                return true;
            }
        }

        return false;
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
            self::$alias_cache = [];
            foreach (Mailbox::all() as $row) {
                $alias_host = is_array($row->meta) ? ($row->meta['alias_host'] ?? null) : null;
                if ($alias_host) {
                    self::$alias_cache[strtolower($alias_host)][strtolower(Email::sanitizeEmail($row->email))] = $row;
                }
            }
        }

        return self::$alias_cache[strtolower(Email::sanitizeEmail($host->email))] ?? [];
    }
}
