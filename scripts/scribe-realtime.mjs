import { readFileSync } from 'node:fs';

function transcribe({ token, audio }) {
  const pcm = Buffer.from(audio, 'base64');
  const url = new URL('wss://api.elevenlabs.io/v1/speech-to-text/realtime');
  url.search = new URLSearchParams({
    token,
    model_id: 'scribe_v2_realtime',
    audio_format: 'pcm_16000',
    language_code: 'es',
    commit_strategy: 'manual',
  });

  return new Promise((resolve, reject) => {
    const socket = new WebSocket(url);
    let sent = false;
    socket.onerror = socket.onclose = () => reject();
    socket.onmessage = ({ data }) => {
      try {
        const message = JSON.parse(data);
        if (message.message_type === 'session_started' && !sent) {
          sent = true;
          // 250 ms of mono PCM16 per frame; commit only the last frame.
          for (let offset = 0; offset < pcm.length; offset += 8000) {
            const end = offset + 8000;
            socket.send(JSON.stringify({
              message_type: 'input_audio_chunk',
              sample_rate: 16000,
              audio_base_64: pcm.subarray(offset, end).toString('base64'),
              commit: end >= pcm.length,
            }));
          }
        } else if (sent && message.message_type === 'committed_transcript' && typeof message.text === 'string') {
          socket.close();
          resolve(message.text);
        } else if (message.message_type !== 'partial_transcript') {
          reject();
        }
      } catch {
        reject();
      }
    };
  });
}

setTimeout(() => process.exit(1), 12000);
try {
  const text = await transcribe(JSON.parse(readFileSync(0, 'utf8')));
  process.stdout.write(JSON.stringify({ text }), () => process.exit(0));
} catch {
  process.exit(1);
}
