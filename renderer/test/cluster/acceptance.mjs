// Cluster acceptance of the session renderer over several pods, without dependencies (in the image under
// /app/test/cluster/acceptance.mjs). The operator runs the phases one by one and deletes a pod or starts a rolling
// restart between them; the session keys stay in a state file under /tmp (mode 600, deleted by the phase `close`).
// The output never shows a session key or the token: only incarnations (the 16 hex before the dot), counts and verdicts.
//
//   RENDER_ACCEPTANCE_TOKEN=<caller token> node test/cluster/acceptance.mjs --endpoint=http://<sessions service>:8080 --phase=open --sessions=12
//
// Endpoint: --endpoint or RENDER_ACCEPTANCE_ENDPOINT. Token: only RENDER_ACCEPTANCE_TOKEN (empty = no token).
// Phases: open, use, after-pod-loss, during-drain, close; `smoke` runs open, use and close in one go.
// Every run ends with `RESULT: PASS` (exit 0) or `RESULT: FAIL` (exit 1); a usage error exits 2.
import fs from 'node:fs';

const STATE_FILE = '/tmp/ddd-agent-browser-acceptance.json';
const SESSION_KEY_PATTERN = /^[0-9a-f]{16}\.[0-9a-f]{32}$/;
const ACTION_TIMEOUT_MS = 70_000;
const ACTIONS_PER_SESSION = 20;
const PHASES = ['open', 'use', 'after-pod-loss', 'during-drain', 'close', 'smoke'];

const parseArguments = argv => {
  const options = {};
  for (const argument of argv) {
    const match = /^--([a-z-]+)(?:=(.*))?$/.exec(argument);
    if (!match) throw new Error(`unknown argument ${argument}`);
    options[match[1]] = match[2] ?? 'true';
  }
  for (const name of Object.keys(options)) {
    if (!['endpoint', 'phase', 'sessions', 'duration', 'token'].includes(name)) throw new Error(`unknown option --${name}`);
  }
  if (options.token !== undefined) throw new Error('the token is read only from RENDER_ACCEPTANCE_TOKEN (never an option: it would show in the process list)');
  return options;
};

const say = line => process.stdout.write(line + '\n');
const incarnationOf = sessionKey => (typeof sessionKey === 'string' && SESSION_KEY_PATTERN.test(sessionKey) ? sessionKey.slice(0, 16) : 'malformed');

/** Counts per incarnation as `0f1e2d3c4b5a6978=4 1a2b…=4`. */
const formatDistribution = sessionKeys => {
  const counts = new Map();
  for (const sessionKey of sessionKeys) counts.set(incarnationOf(sessionKey), (counts.get(incarnationOf(sessionKey)) ?? 0) + 1);
  return [...counts.entries()].sort(([left], [right]) => (left < right ? -1 : 1)).map(([incarnation, count]) => `${incarnation}=${count}`).join(' ') || '(none)';
};

const readState = () => {
  if (!fs.existsSync(STATE_FILE)) throw new Error(`no state file ${STATE_FILE}: run --phase=open first`);
  return JSON.parse(fs.readFileSync(STATE_FILE, 'utf8'));
};

const writeState = state => {
  fs.writeFileSync(STATE_FILE, JSON.stringify(state), { mode: 0o600 });
  fs.chmodSync(STATE_FILE, 0o600);
};

/**
 * One session route. Answers {httpStatus, reason, cause, sessionKey, error, retryAfter}; a transport failure is
 * httpStatus 0. Never logs the body.
 */
const callSession = async (endpoint, token, action, body) => {
  const headers = { 'Content-Type': 'application/json' };
  if (token) headers['X-Render-Token'] = token;
  try {
    const response = await fetch(`${endpoint}/browser/session/${action}`, { method: 'POST', headers, body: JSON.stringify(body), signal: AbortSignal.timeout(ACTION_TIMEOUT_MS) });
    const text = await response.text();
    let parsed = null;
    try {
      parsed = JSON.parse(text);
    } catch {
      parsed = null;
    }
    const data = parsed?.data ?? {};
    return {
      httpStatus: response.status,
      reason: typeof data.reason === 'string' ? data.reason : null,
      cause: typeof data.cause === 'string' ? data.cause : null,
      sessionKey: typeof data.sessionKey === 'string' ? data.sessionKey : null,
      error: typeof parsed?.error === 'string' ? parsed.error.slice(0, 160) : null,
      retryAfter: response.headers.get('retry-after'),
    };
  } catch (error) {
    return { httpStatus: 0, reason: null, cause: null, sessionKey: null, error: String(error.name ?? error).slice(0, 80), retryAfter: null };
  }
};

/** A short, key-free description of an answer for the output. */
const describe = answer => (answer.httpStatus === 200 ? `${answer.reason}${answer.cause ? ` (${answer.cause})` : ''}` : `HTTP ${answer.httpStatus}${answer.error ? `: ${answer.error}` : ''}`);

const isOk = answer => answer.httpStatus === 200 && answer.reason === 'OK';
/** A 429 of a create: every session of the class is open on every pod (expected at full occupancy, never an error). */
const isBusy = answer => answer.httpStatus === 429;
const isGone = answer => answer.httpStatus === 200 && answer.reason === 'SESSION_GONE';
const listOthers = answers => (answers.length ? `; others: ${[...new Set(answers.map(describe))].join(', ')}` : '');

/** The two actions `use` alternates; neither needs a page or the internet. */
const sessionAction = (sessionKey, index) => (index % 2 === 0 ? ['tabs', { sessionKey, action: 'list' }] : ['log', { sessionKey, since: 0 }]);

const verdict = (context, name, passed, detail) => {
  context.passed &&= passed;
  say(`  ${passed ? 'PASS' : 'FAIL'}  ${name}${detail ? `: ${detail}` : ''}`);
};

const phaseOpen = async context => {
  if (fs.existsSync(STATE_FILE)) {
    verdict(context, 'no earlier run left', false, `${STATE_FILE} exists: run --phase=close first`);
    return;
  }
  say(`phase open: ${context.sessions} sessions at once, then one more`);
  const answers = await Promise.all(Array.from({ length: context.sessions }, () => callSession(context.endpoint, context.token, 'open', {})));
  const opened = answers.filter(answer => isOk(answer) && SESSION_KEY_PATTERN.test(answer.sessionKey ?? '')).map(answer => answer.sessionKey);
  writeState({ endpoint: context.endpoint, sessionKeys: opened });
  const busy = answers.filter(isBusy);
  const failures = answers.filter(answer => !isOk(answer) && !isBusy(answer));
  verdict(context, 'every create answered OK with a key of the form <incarnation>.<secret>', opened.length === context.sessions, `${opened.length} of ${context.sessions}${busy.length ? `; busy (429): ${busy.length} — --sessions is above the capacity (pods × cap)` : ''}${listOthers(failures)}`);
  say(`  distribution by incarnation: ${formatDistribution(opened)}`);
  const firstActions = await runActions(context, opened, 1);
  const goneAtOnce = firstActions.filter(({ outcomes }) => isGone(outcomes[0])).length;
  const notOk = firstActions.filter(({ outcomes }) => !isOk(outcomes[0])).map(({ outcomes }) => outcomes[0]);
  verdict(context, 'every new session answers its first action (never SESSION_GONE)', notOk.length === 0, `${opened.length - notOk.length} of ${opened.length}${goneAtOnce ? `, SESSION_GONE: ${goneAtOnce}` : ''}${listOthers(notOk)}`);
  verdict(context, 'the sessions are spread over more than one pod', new Set(opened.map(incarnationOf)).size > 1, `${new Set(opened.map(incarnationOf)).size} pods`);
  const extra = await callSession(context.endpoint, context.token, 'open', {});
  if (extra.httpStatus === 200 && extra.sessionKey) {
    await callSession(context.endpoint, context.token, 'close', { sessionKey: extra.sessionKey });
  }
  verdict(context, `create number ${context.sessions + 1} answers 429 with Retry-After`, extra.httpStatus === 429 && extra.retryAfter !== null, describe(extra));
};

const runActions = async (context, sessionKeys, actionsPerSession) => {
  const results = await Promise.all(sessionKeys.map(async sessionKey => {
    const outcomes = [];
    for (let index = 0; index < actionsPerSession; index++) {
      const [action, body] = sessionAction(sessionKey, index);
      outcomes.push(await callSession(context.endpoint, context.token, action, body));
    }
    return { sessionKey, outcomes };
  }));
  return results;
};

const phaseUse = async context => {
  const state = readState();
  say(`phase use: ${ACTIONS_PER_SESSION} actions per session over the service, ${state.sessionKeys.length} sessions (${formatDistribution(state.sessionKeys)})`);
  const results = await runActions(context, state.sessionKeys, ACTIONS_PER_SESSION);
  const all = results.flatMap(result => result.outcomes);
  const ok = all.filter(answer => answer.httpStatus === 200 && answer.reason === 'OK');
  const others = all.filter(answer => !(answer.httpStatus === 200 && answer.reason === 'OK'));
  verdict(context, 'every action answered OK', state.sessionKeys.length > 0 && others.length === 0, `${ok.length} of ${all.length}${others.length ? `; others: ${[...new Set(others.map(describe))].join(', ')}` : ''}`);
};

const phaseAfterPodLoss = async context => {
  const state = readState();
  say(`phase after-pod-loss: one action per session, ${state.sessionKeys.length} sessions (${formatDistribution(state.sessionKeys)})`);
  const results = await runActions(context, state.sessionKeys, 2);
  const byIncarnation = new Map();
  for (const { sessionKey, outcomes } of results) {
    const incarnation = incarnationOf(sessionKey);
    if (!byIncarnation.has(incarnation)) byIncarnation.set(incarnation, { ok: 0, podGone: 0, other: [], sessionKeys: [] });
    const entry = byIncarnation.get(incarnation);
    entry.sessionKeys.push(sessionKey);
    for (const answer of outcomes) {
      if (answer.httpStatus === 200 && answer.reason === 'OK') entry.ok++;
      else if (answer.httpStatus === 200 && answer.reason === 'SESSION_GONE' && answer.cause === 'podGone') entry.podGone++;
      else entry.other.push(describe(answer));
    }
  }
  const goneIncarnations = [];
  let consistent = true;
  for (const [incarnation, entry] of [...byIncarnation.entries()].sort(([left], [right]) => (left < right ? -1 : 1))) {
    const podState = entry.podGone > 0 && entry.ok === 0 && entry.other.length === 0 ? 'gone' : entry.ok > 0 && entry.podGone === 0 && entry.other.length === 0 ? 'ok' : 'mixed';
    if (podState === 'gone') goneIncarnations.push(incarnation);
    if (podState === 'mixed') consistent = false;
    say(`  pod ${incarnation}: ${entry.sessionKeys.length} sessions, ${entry.ok} OK, ${entry.podGone} SESSION_GONE (podGone)${entry.other.length ? `, others: ${[...new Set(entry.other)].join(', ')}` : ''} → ${podState}`);
  }
  verdict(context, 'the sessions of the deleted pod answer SESSION_GONE (podGone)', goneIncarnations.length > 0, `${goneIncarnations.length} pod(s) gone`);
  if (goneIncarnations.length === 0 && consistent) {
    say('  note: no pod is gone and every session answers. A pod deleted in order (kubectl delete pod) drains and keeps serving its sessions over the peer port until it has really ended: run this phase again once the pod has disappeared, or delete it hard (kubectl delete pod --grace-period=0 --force)');
  }
  verdict(context, 'the sessions of every other pod answer OK, none mixed', consistent && byIncarnation.size > goneIncarnations.length, `${byIncarnation.size - goneIncarnations.length} pod(s) ok`);
  const kept = state.sessionKeys.filter(sessionKey => !goneIncarnations.includes(incarnationOf(sessionKey)));
  writeState({ ...state, sessionKeys: kept });
  say(`  ${kept.length} sessions kept for the next phases`);
};

const phaseDuringDrain = async context => {
  const state = readState();
  const durationSeconds = context.durationSeconds;
  const oldIncarnations = [...new Set(state.sessionKeys.map(incarnationOf))];
  say(`phase during-drain: for ${durationSeconds} s every 5 s one action per session (${formatDistribution(state.sessionKeys)}) and one new session`);
  const deadline = Date.now() + durationSeconds * 1000;
  let actions = 0;
  const failures = [];
  const newSessionKeys = [];
  const createFailures = [];
  const newSessionFailures = [];
  let busyCreates = 0;
  let rounds = 0;
  while (Date.now() < deadline) {
    rounds++;
    const results = await runActions(context, state.sessionKeys, 1);
    for (const { outcomes } of results) {
      actions++;
      if (!(outcomes[0].httpStatus === 200 && outcomes[0].reason === 'OK')) failures.push(describe(outcomes[0]));
    }
    const created = await callSession(context.endpoint, context.token, 'open', {});
    if (isOk(created) && created.sessionKey) {
      newSessionKeys.push(created.sessionKey);
      const [action, body] = sessionAction(created.sessionKey, 0);
      const firstAction = await callSession(context.endpoint, context.token, action, body);
      if (!isOk(firstAction)) newSessionFailures.push(firstAction);
      await callSession(context.endpoint, context.token, 'close', { sessionKey: created.sessionKey });
    } else if (isBusy(created)) {
      busyCreates++;
    } else {
      createFailures.push(created);
    }
    await new Promise(resolve => setTimeout(resolve, 5000));
  }
  verdict(context, 'the sessions of the draining pods keep answering', failures.length === 0 && actions > 0, `${actions - failures.length} of ${actions} OK in ${rounds} rounds${failures.length ? `; others: ${[...new Set(failures)].join(', ')}` : ''}`);
  verdict(context, 'new sessions are created during the rollout (a 429 at full occupancy is busy, not an error)', createFailures.length === 0 && newSessionKeys.length > 0, `${newSessionKeys.length} of ${rounds}, busy (429): ${busyCreates}${listOthers(createFailures)}`);
  verdict(context, 'every new session answers its first action (never SESSION_GONE)', newSessionFailures.length === 0, `${newSessionKeys.length - newSessionFailures.length} of ${newSessionKeys.length}${listOthers(newSessionFailures)}`);
  const newOnOld = newSessionKeys.filter(sessionKey => oldIncarnations.includes(incarnationOf(sessionKey)));
  say(`  new sessions by incarnation: ${formatDistribution(newSessionKeys)}; on a pod of the kept sessions: ${newOnOld.length} (each must be a pod that had not been told to stop yet: compare with the rollout order)`);
};

const phaseClose = async context => {
  const state = readState();
  say(`phase close: ${state.sessionKeys.length} sessions (${formatDistribution(state.sessionKeys)})`);
  const answers = await Promise.all(state.sessionKeys.map(sessionKey => callSession(context.endpoint, context.token, 'close', { sessionKey })));
  const closed = answers.filter(answer => answer.httpStatus === 200 && (answer.reason === 'CLOSED' || answer.reason === 'SESSION_GONE'));
  const others = answers.filter(answer => !closed.includes(answer));
  fs.rmSync(STATE_FILE, { force: true });
  verdict(context, 'every session closed (or already gone)', others.length === 0, `${closed.length} of ${answers.length}${others.length ? `; others: ${[...new Set(others.map(describe))].join(', ')}` : ''}`);
  say(`  state file removed`);
};

const main = async () => {
  let options;
  try {
    options = parseArguments(process.argv.slice(2));
  } catch (error) {
    say(`usage error: ${error.message}`);
    return 2;
  }
  const endpoint = (options.endpoint ?? process.env.RENDER_ACCEPTANCE_ENDPOINT ?? '').replace(/\/+$/, '');
  const phase = options.phase ?? '';
  const sessions = Number.parseInt(options.sessions ?? '12', 10);
  const durationSeconds = Number.parseInt(options.duration ?? '120', 10);
  if (!/^https?:\/\//.test(endpoint) || !PHASES.includes(phase) || !(sessions > 0) || !(durationSeconds > 0)) {
    say(`usage: RENDER_ACCEPTANCE_TOKEN=… node acceptance.mjs --endpoint=http://<service>:8080 --phase=${PHASES.join('|')} [--sessions=12] [--duration=120]`);
    return 2;
  }
  const context = { endpoint, token: process.env.RENDER_ACCEPTANCE_TOKEN ?? '', sessions, durationSeconds, passed: true };
  say(`renderer acceptance, phase ${phase}, token ${context.token ? 'set' : 'not set'}`);
  try {
    const phases = phase === 'smoke' ? [phaseOpen, phaseUse, phaseClose] : [{ open: phaseOpen, use: phaseUse, 'after-pod-loss': phaseAfterPodLoss, 'during-drain': phaseDuringDrain, close: phaseClose }[phase]];
    for (const runPhase of phases) await runPhase(context);
  } catch (error) {
    verdict(context, 'phase ran', false, error.message);
  }
  say(`RESULT: ${context.passed ? 'PASS' : 'FAIL'}`);
  return context.passed ? 0 : 1;
};

process.exitCode = await main();
