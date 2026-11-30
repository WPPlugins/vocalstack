# vocalstack/sdk

The VocalStack speech API for PHP (8.1 or newer, synchronous): one client,
`VocalStack\VocalStack`, with one group per resource. Requests go through a
pluggable HTTP client (cURL by default); answers are associative arrays
decoded from the API's JSON, with the wire's camelCase keys, as the API's one
OpenAPI document (`/v1/openapi.json`) describes them.

Read more about the [VocalStack PHP SDK](https://vocalstack.com/#developers) and our other SDKs on the [VocalStack website](https://vocalstack.com/).

```php
<?php
require 'vendor/autoload.php';

use VocalStack\VocalStack;

$vs = new VocalStack(apiKey: getenv('VOCALSTACK_API_KEY'));            // baseUrl defaults to https://api.vocalstack.com
$tx = $vs->transcriptions->create(['url' => 'https://example.com/talk.mp3']);  // or create(file: 'talk.mp3')
$job = $vs->jobs->wait($tx['job']['recordingId']);                     // done | failed | cropping
$snap = $vs->recordings->transcript($job['recordingId']);
echo implode(' ', array_column($snap['sentences'], 'text')), "\n";
file_put_contents('talk.srt', $vs->recordings->export($job['recordingId'], 'srt'));
```

<!-- sdk-docs: generated from the VocalStack API guides; edits here are overwritten -->

## Install

```sh
composer require vocalstack/sdk
```

## Guides

- [Quickstart](https://github.com/vocalstack/php-sdk/blob/main/docs/quickstart.md): An API key, the SDK, and your first transcript in a dozen lines.
- [Transcribe a file](https://github.com/vocalstack/php-sdk/blob/main/docs/transcribe-a-file.md): Upload a file, wait for its job, read the transcript and export it. Asynchronous; nothing to keep open.
- [Transcribe a link](https://github.com/vocalstack/php-sdk/blob/main/docs/transcribe-a-link.md): The server fetches a public URL, a YouTube video or a post on a video or audio site, then transcribes it like a file. Asynchronous, with a fetch phase first.
- [Search your transcriptions](https://github.com/vocalstack/php-sdk/blob/main/docs/search-transcriptions.md): Find transcriptions by words in their name or link, site, language, kind, tag and date, keep the shared ones, and play each with its share code.
- [Stream a microphone](https://github.com/vocalstack/php-sdk/blob/main/docs/stream-a-microphone.md): Live audio in, transcript events out, over one WebSocket. Drafts replace the live tail; commits append.
- [Stream a file at full speed](https://github.com/vocalstack/php-sdk/blob/main/docs/stream-a-file.md): Send a file's bytes through a realtime session and read the transcript as fast as the server makes it. Nothing is stored.
- [Go live](https://github.com/vocalstack/php-sdk/blob/main/docs/go-live.md): Publish live audio to a stored transcription, and put it on a broadcast link listeners open. Control is HTTP; audio is one WebSocket.
- [Listen](https://github.com/vocalstack/php-sdk/blob/main/docs/listen.md): Follow a transcription as it happens, in any language: subscribe, catch up from a snapshot, then apply live frames in order.
- [Live translation and spoken translations](https://github.com/vocalstack/php-sdk/blob/main/docs/translation-and-voices.md): Translate a stream as it is spoken, and have each translated sentence spoken back in a voice. Text frames and audio clips, over the same socket.
- [Connect an app with one click](https://github.com/vocalstack/php-sdk/blob/main/docs/connect-an-app.md): Let the people who use your app connect their VocalStack account with one Authenticate click — OAuth 2.0 authorization code with PKCE, where the access token is an API key — instead of pasting a key.
- [Errors, retries and limits](https://github.com/vocalstack/php-sdk/blob/main/docs/errors-and-limits.md): One error envelope everywhere; what to retry (429, 503 unavailable) and how to make a retry safe (Idempotency-Key); credit, plan limits and the 402s.

<!-- /sdk-docs -->

## What is what

| Name | What it is | Group |
|---|---|---|
| realtime session | a signed token plus one socket; nothing stored | `$vs->realtime` |
| broadcast | the link listeners open | `$vs->broadcasts` |
| transcription | a file, link, microphone or stream, transcribed and stored | `$vs->transcriptions` |
| recording | one take inside a broadcast or a transcription | `$vs->recordings` |
| job | a file or link recording's transcription work | `$vs->jobs` |

The other groups: `$vs->corrections`, `$vs->shareLinks`, `$vs->speakers`,
`$vs->voices`, `$vs->search`, `$vs->me`, `$vs->connect`, `$vs->billing`, `$vs->languages`,
`$vs->rtmp`, `$vs->events`, `$vs->meta`. Method names are the document's
`operationId`s in camelCase (`broadcasts->startRecording` is
`POST /v1/broadcasts/{id}/recordings`). Ids are positional; a request body is
one array with the wire's camelCase keys (`['settings' => ['spokenLanguage' => 'en']]`);
a few fixed options are named arguments (`idempotencyKey:`, `lang:`,
`listenerToken:`). Lists return lists (every page of a paged list; the
`...Page` methods read one); binary answers (`recordings->export`,
`recordings->clip`, `speakers->sample`, ...) return the bytes as a string.

A file to upload is a path string, a stream resource, or
`VocalStack\Upload::bytes($data, 'name.mp3')`. Paths and streams are streamed,
never read whole into memory.

```php
new VocalStack(
    apiKey: null,           // an API key (vs_key_...), for a server
    baseUrl: null,          // default https://api.vocalstack.com
    token: null,            // or: an access token / browser token, or a callable returning one
    actingPrincipal: null,  // act for an organization (X-Acting-Principal)
    deviceId: null,
    maxRetries: 2,          // 429s, and 503 unavailable on safe calls, retried after Retry-After
    timeout: 300.0,         // seconds, for the default cURL client
    readyDeadline: 30.0,    // how long a socket may take to report ready
    httpClient: null,       // your own VocalStack\Http\HttpClient (WordPress, a framework, a test)
);
```

### Your own HTTP client

`ext-curl` is used only by the default `VocalStack\Http\CurlHttpClient`.
Implement `VocalStack\Http\HttpClient` to send requests your own way:

```php
interface HttpClient
{
    public function send(string $method, string $url, array $headers, string|MultipartBody|null $body): HttpResponse;
}
```

A `MultipartBody` streams through `chunks()`, or exposes `parts()`: each
`MultipartPart` is a field (`value`) or a file (`upload->path` or
`upload->stream`, with `filename` and `contentType`). Never follow redirects;
answer 4xx/5xx as responses; throw `VocalStack\Http\ConnectionException` when
no answer came.

## Realtime sessions and live recordings

Realtime needs `phrity/websocket` (`composer require phrity/websocket:^3`);
nothing else does.

```php
use function VocalStack\paceRealtime;

// Nothing stored: a file through one socket.
$result = $vs->realtime->transcribeFile('meeting.mp3', ['spokenLanguage' => 'en']);
echo $result->text(), "\n";

// A stored live transcription: start a recording, stream raw PCM
// (f32le, 16 kHz, mono) into the publisher socket.
$tx = $vs->transcriptions->createLive(['name' => 'Standup']);
$grant = $vs->transcriptions->startRecording($tx['id']);
$stream = $vs->recordings->publish($grant);
foreach (paceRealtime($stream, $pcm) as $event) {   // sends at realtime speed, then eof()
    if ($event['type'] === 'transcript.committed') {
        echo $event['segment']['speaker'], ' ', $event['segment']['text'], "\n";
    }
}
$stream->close();
```

PHP has no event loop: `foreach ($session as $event)` (or `$session->events()`)
blocks until the next transcript event, and `$session->poll($seconds)` returns
what arrives within that time, so a sender can read between sends
(`paceRealtime` does).

`sendAudio` also reads the socket, without waiting: frames that have arrived
are kept for the next `poll()` or `events()`, and `onFrame` can be called for
them inside `sendAudio`. Audio and control frames (`update`, `eof`, `cancel`)
sent from that callback go out after the audio of the call it ran in, in the
order they were called.

- `transcript.draft` frames **fully replace** the live tail; never append them.
- `transcript.committed` segments are immutable, gapless by `segment.seq`,
  and carry word timings.
- A reconnect of a live session says `last_seq=<n>` in the stream URL's query,
  the highest `seq` of the committed lines it received (nothing before the
  first), so the server sends only the lines after it. A server that does not
  read it sends first the committed lines the client may not have received,
  with their own `seq` and `sentenceId`, and a line that did arrive then comes
  a second time: the session's events deliver it twice (keep lines by `seq`).
- A connection that dies without closing (a network change, a frozen path) is
  noticed: every connect says `heartbeat=1` in the stream URL's query, and a
  server that answers with `heartbeatS` on `session.ready` sends a
  `session.heartbeat` frame that often, whatever the session is doing. When
  nothing at all arrived for three times `heartbeatS` (12 s at most: the server
  says 1 to 4 s) the socket is dropped and the session goes on as after a socket lost
  with no close frame. The reconnect after any live socket lost with no close
  frame (also one whose server died) offers the audio still kept
  (`kept_from=<byte>`), and sends it again from the byte `session.ready` names
  (`resumeFrom`), so what the lost socket swallowed is not lost; when it names
  none, nothing is sent again. A server that sends no `heartbeatS` is never
  judged by its silence, and a client whose own timers stood still (a blocked
  thread, a sleeping machine) starts the count again. `heartbeat: false` on `connect` and `publish`
  turns it off. It is noticed when the session is next used (a send, `poll`, or the
  iterator), since PHP runs nothing in between; a session used less often than
  every half `heartbeatS` is never judged. An app that only sends is judged at
  each send, until 8 MB of events it has not read are waiting; read them (`poll`).
  `transcribeFile` and `transcribeUrl`, and their `onCommit`, are for file and link sessions, which start over instead; they keep one line per
  `seq`, the last received.
- A reconnect try after such a drop that gets no answer at all is
  made again on the same waits, four such tries at most (about 1, 2, 3 and 4
  seconds apart, the last within 13 seconds of the drop), then the session ends with `engine_lost`; an answered
  refusal for good still ends it at once.
- A dropped connection ends the realtime session (to go on, create a new one), except after a restart close (1012) or when the server it was on died: the SDK then reconnects to the same `streamUrl` and the realtime session goes on. A restart close that comes before `session.ready` is followed the same way inside `connect` (about 1, 2 and 4 s apart, three more tries at most), so it is not an error of the first connect.
- After a restart close (1012, a server being replaced), when the server says
  how many bytes it took (`taken=`, said only for `input.kind` `live`), the SDK
  sends the audio after that byte again. For this a session keeps
  the last 30 seconds of audio sent, about 1.9 MB at 16 kHz mono.
  `resendBufferS` (or `resendBufferBytes`) on `connect` and `publish` changes
  the size, `0` keeps nothing, and `onAudioLost(int $bytes)` is called when some
  audio could not be sent again. A file given to `sendFile` or `transcribeFile`
  is not kept: on a live session it is read again from the byte the server
  named; on a file session (`input.kind` `file`), where the server names no
  byte and keeps nothing of an upload it did not finish, it is sent again from
  its first byte. So give a path or a seekable stream rather than a stream that
  can be read only once (with such a stream a file session then ends with
  `engine_lost`). `publish` sizes the buffer for the publisher's format, 16 kHz mono
  f32le (64,000 bytes a second).
- The reconnect happens inside `poll()`, `events()` and `sendAudio`, so a
  caller that only sends audio and reads later is carried on as well (about a
  second after the send that read the close). The waits between its
  tries are taken in steps: while the session waits, a `poll($seconds)` returns
  within its time and `sendAudio` does not wait at all, so the application can
  go on sending or call `close()`.
  Three things still block the call that does them: a connect attempt (until
  the server says ready, at most `readyDeadline` in all), sending the kept
  audio again (at most the buffer, or the 4 MB of audio that may wait), and
  sending the rest of a file when the restart came after `sendFile` returned.
- When the session could not be carried on (the reconnect was refused for
  good, or its tries ran out) it ends with an error. A caller that only sends
  learns of it without reading: `ended()` is true, `onAudioLost` is called
  with the bytes that were waiting for the next socket and then with the size
  of every `sendAudio` made after the end, and the next `poll()` or `events()`
  throws the error, once. `sendAudio` itself never throws.
- A file or link session's socket URL says `refile=1` when the client can
  start over: for a file, that it can be read and sent again; for a link, that
  whoever collects the lines drops them when the run starts again. Only then
  does the server, when its machine stops or its engine is lost mid-way, drop
  the socket and transcribe again from the start on the next one; without
  `refile` such a session ends with a retryable `engine_lost` (create a new
  session). `transcribeFile` says it by itself for a source it can read again and
  `transcribeUrl` always does; with `connect`, pass `refile: true` when you send a file
  you can read again with `sendFile`, or collect a link's lines yourself and
  start them over. When a run starts again the transcript starts over:
  `seq` and `sentenceId` begin at 0 again, times are those of the new run, and
  `onCommit` and the session's events deliver the lines again from the first.
  `transcribeFile` and `transcribeUrl` return the last run alone.
- The first connect follows an upgrade answered 503 with `Retry-After` (a
  server that is stopping while another has a place): it waits that long, 30
  seconds at most, and opens the same `streamUrl` again, three more tries at
  most, the same tries a restart close before `session.ready` gets. A 503
  without `Retry-After` is the connect's error, as before.
- `sendFile` returns when `eof` is written or waits for the next socket, and
  also when the session ended first: closed by you, ended by the server, or
  failed. How a session ended comes once, from `events()`, which throws the
  session's error (also a file that changed or could not be read again after a
  restart). `sendFile` throws only what reading the source throws on its first
  pass (no such file), and the session is then closed.
- Every connect of a session that keeps audio adds `resend=<ms>` to the stream
  URL's query, the length of its buffer in milliseconds (`resend=30000` by
  default), so the server knows this client sends again after a restart and
  how far back; a session with the buffer set to `0` does not. With a buffer
  under 22 seconds the server keeps the old behaviour on a restart.
- A reconnect the server answers with 503 "try again" is tried for up to about
  95 seconds before the session ends with `engine_lost` (it was about 7
  seconds: three tries). To stop sooner, `close()` the session yourself.
- A 503 that carries `Retry-After` is tried again after exactly that long
  (spread upward only, by 30% at most), not after the longer of it and the
  session's own 1, 2, 4, 8, 15 s waits, and does not move those waits on; a
  503 without it keeps them. The 90 seconds in all are the same.

## One-click Connect

```php
use VocalStack\Connect\Pkce;

$verifier = Pkce::verifier();               // keep it on the server, with the state
$challenge = Pkce::challenge($verifier);    // the link's code_challenge (S256)
// ... the dashboard redirects back with ?code=...
$token = $vs->connect->token($code, $verifier, $redirectUri);   // $token['access_token'] is the key
```

## Errors

`VocalStack\VocalStackException` (a `RuntimeException`) carries `errorCode`
(the contract's closed enum; also `errorCode()`), `getMessage()`, `status`,
`retryable`, `details` (quota numbers, code suggestions), `headers`,
`requestId` and `retryAfter()`.

Verified against a language-agnostic conformance suite shared by every
VocalStack SDK and against a running API. For agents: `SKILL.md`.
