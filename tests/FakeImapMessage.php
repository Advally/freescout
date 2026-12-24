<?php

namespace Tests;

/** A stand-in for a fetched message: the methods processMessage calls, no network. */
class FakeImapMessage
{
    public $messageId;
    protected $d;
    public $flags = [];

    public function __construct(array $d)
    {
        $this->d = $d;
        $this->messageId = $d['messageId'];
    }

    protected function people(array $list)
    {
        return array_map(function ($mail) {
            return (object)['mail' => $mail, 'personal' => '', 'host' => substr(strrchr($mail, '@'), 1)];
        }, $list);
    }

    public function getReplyTo()
    {
        return [];
    }

    public function getFrom()
    {
        return $this->people([$this->d['from']]);
    }

    public function getTo()
    {
        return $this->people($this->d['to']);
    }

    public function getCc()
    {
        return $this->people($this->d['cc']);
    }

    public function getBcc()
    {
        return [];
    }

    public function getInReplyTo()
    {
        return $this->d['inReplyTo'] ? '<'.$this->d['inReplyTo'].'>' : '';
    }

    public function getReferences()
    {
        return $this->d['references'] ?: ($this->d['inReplyTo'] ? '<'.$this->d['inReplyTo'].'>' : '');
    }

    public function getHeader()
    {
        return $this->d['header'];
    }

    public function getSubject()
    {
        return $this->d['subject'];
    }

    public function getHTMLBody($replace = false)
    {
        return '<div>hello</div>';
    }

    public function getTextBody()
    {
        return 'hello';
    }

    public function getRawBody()
    {
        return 'hello';
    }

    public function hasAttachments()
    {
        return false;
    }

    public function getAttachments()
    {
        return [];
    }

    public function getDate()
    {
        return null;
    }

    public function setFlag($flag)
    {
        $this->flags[] = $flag;
    }
}
