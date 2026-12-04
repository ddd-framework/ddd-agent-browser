// Preload for the server test of an early signal (`node --import <this file> server.mjs`): loads lib/early-signals.mjs
// (the same module instance server.mjs imports later) and sends this process a SIGTERM before server.mjs is even loaded.
// It waits until the signal has arrived, so the signal lies before the server's takeover for sure.
import '../../lib/early-signals.mjs';

const arrived = new Promise(resolve => process.once('SIGTERM', resolve));
// a signal listener does not keep the event loop alive: without the timer node would end before the signal arrives
const keepAlive = setTimeout(() => {}, 10_000);
process.kill(process.pid, 'SIGTERM');
await arrived;
clearTimeout(keepAlive);
