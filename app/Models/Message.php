<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    use HasFactory;

    const JITSI_CALL_AUDIO_STARTED = 'jitsi_call_audio_started';
    const JITSI_CALL_AUDIO_ENDED = 'jitsi_call_audio_ended';
    const JITSI_CALL_AUDIO_MISSED = 'jitsi_call_audio_missed';
    const JITSI_CALL_VIDEO_STARTED = 'jitsi_call_video_started';
    const JITSI_CALL_VIDEO_ENDED = 'jitsi_call_video_ended';
    const JITSI_CALL_VIDEO_MISSED = 'jitsi_call_video_missed';
    const JITSI_CALL_ACCEPTED = 'jitsi_call_accepted';
    const JITSI_CALL_BUSY = 'jitsi_call_busy';
    const JITSI_PREFIX = 'jitsi_';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [];

    /**
     * @param string|null $msg
     *
     * @return bool
     */
    public static function isCallMessage($msg)
    {
        return is_string($msg) && str_starts_with($msg, self::JITSI_PREFIX);
    }

    /**
     * Translate a jitsi call message key (e.g. "jitsi_call_video_ended"),
     * falling back to a readable label (e.g. "Video call ended").
     *
     * @param string $msg
     * @param array $translations
     *
     * @return string
     */
    public static function getCallMessageLabel($msg, array $translations = [])
    {
        if (!empty($translations[$msg])) {
            return $translations[$msg];
        }

        $parts = explode('_', substr($msg, strlen(self::JITSI_PREFIX)));

        if (count($parts) === 3 && $parts[0] === 'call') {
            [$parts[0], $parts[1]] = [$parts[1], $parts[0]];
        }

        return ucfirst(implode(' ', $parts));
    }

    /**
     * @param string $start
     * @param string $end
     *
     * @return int
     */
    public static function getCallDuration($start, $end)
    {
        $start = Carbon::parse($start);
        $end = Carbon::parse($end);

        return gmdate('H:i:s', abs($start->diffInSeconds($end)));
    }
}
