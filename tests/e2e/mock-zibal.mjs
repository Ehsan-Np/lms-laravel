import { createServer } from 'node:http';

const tracks = new Map();
let nextTrack = 731000;

const server = createServer(async (request, response) => {
  const chunks = [];
  for await (const chunk of request) chunks.push(chunk);
  const raw = Buffer.concat(chunks).toString('utf8');
  let payload = {};
  try { payload = raw ? JSON.parse(raw) : {}; } catch { /* return a controlled provider response below */ }
  response.setHeader('Content-Type', 'application/json');
  response.setHeader('Cache-Control', 'no-store');

  if (request.url === '/health') {
    response.writeHead(200).end(JSON.stringify({ ok: true }));
    return;
  }
  if (request.method === 'POST' && request.url === '/request') {
    const trackId = String(nextTrack++);
    tracks.set(trackId, Number(payload.amount));
    response.writeHead(200).end(JSON.stringify({ result: 100, trackId, message: 'Success' }));
    return;
  }
  if (request.method === 'POST' && request.url === '/verify') {
    const trackId = String(payload.trackId || '');
    const amount = tracks.get(trackId);
    if (!amount) {
      response.writeHead(200).end(JSON.stringify({ result: 201, amount: 0, refNumber: 'E2E-UNKNOWN' }));
      return;
    }
    response.writeHead(200).end(JSON.stringify({ result: 100, amount, refNumber: `E2E-${trackId}`, cardNumber: '6037****0000' }));
    return;
  }
  response.writeHead(404).end(JSON.stringify({ result: 0, message: 'Not found' }));
});

server.listen(8099, '0.0.0.0');
