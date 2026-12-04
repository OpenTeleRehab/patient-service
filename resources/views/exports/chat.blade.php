<style>
    body {
        font-family: 'Khmer OS', serif;
    }
    h1, h2, h3, h4, h5, h6,
    p {
        margin: 0;
    }
    table {
        border-collapse: collapse;
        margin-bottom: 30px;
        width: 100%;
    }
    table, th, td {
        border: 1px solid black;
    }
    th, td {
        padding: 5px;
        vertical-align: top;
        width: 200px;
    }
</style>

<img width="190" src="http://localhost/images/logo-horizontal.svg" alt="Logo">

<h1>{{ $translations['chat_message.history'] ?? 'User Chat/Video Call History' }}</h1>

{{-- mPDF keeps a whole table in memory until it ends: a single one of 10000 messages needed more than PHP may use --}}
@foreach (array_chunk($messages, 500) ?: [[]] as $tableMessages)
<table>
    <thead>
        <tr>
            <th scope="col" align="left">{{ $translations['common.name'] ?? 'Name' }}</th>
            <th scope="col" align="left">{{ $translations['common.message'] ?? 'Message' }}</th>
            <th scope="col" align="left">{{ $translations['common.datetime'] ?? 'Date Time' }}</th>
        </tr>
    </thead>

    <tbody>
        @foreach ($tableMessages as $message)
            <tr>
                <th scope="row" align="left">{{ ($message['u']['username'] ?? null) === $patient['username'] ? $patient['name'] : $therapist['name'] }}</th>
                <td align="left">
                    @php($msg = $message['msg'] ?? '')
                    @if (\App\Models\Message::isCallMessage($msg))
                        {{ \App\Models\Message::getCallMessageLabel($msg, $translations) }}
                        @if (in_array($msg, [\App\Models\Message::JITSI_CALL_AUDIO_ENDED, \App\Models\Message::JITSI_CALL_VIDEO_ENDED]) && isset($message['ts'], $message['editedAt']))
                            {{ \App\Models\Message::getCallDuration($message['ts'], $message['editedAt']) }}
                        @endif
                    @elseif (isset($message['file']))
                        {{ $message['file']['name'] ?? $message['file']['_id'] }}
                        @if (!empty($message['file']['is_missing']))
                            ({{ $translations['chat_attachment.download_failed'] ?? 'This file could not be downloaded' }})
                        @endif
                        @php($caption = ($message['attachments'][0]['description'] ?? '') ?: ($message['attachments'][0]['image_alt'] ?? ''))
                        @if ($caption)
                            <br>
                            {{ $caption }}
                        @endif
                    @else
                        {{ $msg }}
                    @endif
                </td>
                {{-- When it was sent: _updatedAt moves on every edit (a call's status, a corrected text) --}}
                <td align="left">{{ !empty($message['ts']) ? Carbon\Carbon::parse($message['ts'])->timezone($timezone)->format(config('settings.datetime_format')) : '' }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
@endforeach
