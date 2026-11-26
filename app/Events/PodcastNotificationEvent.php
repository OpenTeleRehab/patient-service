<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PodcastNotificationEvent
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @var string
     */
    public $token;

    /**
     * @var string
     */
    public $id;

    /**
     * @var string
     */
    public $rid;

    /**
     * @var string
     */
    public $title;

    /**
     * @var string
     */
    public $body;

    /**
     * iOS PushKit token of the device holding `$token`, if it registered one: the event is per device.
     *
     * @var string|null
     */
    public $voipToken;

    /**
     * The user the push is for: a call start's `call_token` is made for them.
     *
     * @var \App\Models\User|null
     */
    public $recipient;

    /**
     * Chat user id of who sent the message: a call start's room.
     *
     * @var string|null
     */
    public $senderChatUserId;

    /**
     * Create a new event instance.
     *
     * @param string $token
     * @param string $id
     * @param string $rid
     * @param string $title
     * @param string $body
     * @param string|null $voipToken
     * @param \App\Models\User|null $recipient
     * @param string|null $senderChatUserId
     *
     * @return void
     */
    public function __construct($token, $id, $rid, $title, $body, $voipToken = null, $recipient = null, $senderChatUserId = null)
    {
        $this->token = $token;
        $this->id = $id;
        $this->rid = $rid;
        $this->title = $title;
        $this->body = $body;
        $this->voipToken = $voipToken;
        $this->recipient = $recipient;
        $this->senderChatUserId = $senderChatUserId;
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return \Illuminate\Broadcasting\Channel|array
     */
    public function broadcastOn()
    {
        return new PrivateChannel('channel-name');
    }
}
