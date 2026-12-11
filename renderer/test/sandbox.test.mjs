// Unit tests of Chrome's sandbox: the launch options (chromiumSandbox, no --no-sandbox in the switches Patchright
// computes itself), the state read from a fake /proc tree (cmdline with and without --no-sandbox, Seccomp 0 and 2), and
// the start that fails when the setting asks for the sandbox but the processes run without it. `npm test`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { chromium } from 'patchright';
import { chromeLaunchOptions, chromeSandboxStateOf, launchChrome, watchChromeSandbox } from '../lib/chrome.mjs';
import { findChromeBrowserPids, findForbiddenSandboxSwitches, judgeChromeSandbox, readChromeProcessTree, readSandboxViolations, splitCommandLine } from '../lib/chrome-sandbox-state.mjs';

/**
 * Writes a fake /proc: one directory per process with `status` (PPid, Seccomp) and `cmdline` (NUL-separated, or one
 * space-joined string as Chrome's zygote children rewrite it).
 *
 * @param {Array<{pid: number, parentPid: number, seccomp: number, argv: string[], joined?: boolean}>} processes
 * @returns {string} the fake proc root
 */
const writeFakeProc = processes => {
  const procRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'fake-proc-'));
  fs.mkdirSync(path.join(procRoot, 'self'));
  for (const { pid, parentPid, seccomp, filters = seccomp === 2 ? 1 : 0, argv, joined = false, namespaces = null } of processes) {
    const directory = path.join(procRoot, String(pid));
    fs.mkdirSync(directory);
    // namespaces: a renderer in the sandbox's own pid (one per renderer), net and user namespaces, every other process in
    // the pod's; `false` for a namespace leaves its link out (unreadable)
    const isRenderer = argv.includes('--type=renderer');
    const links = { pid: isRenderer ? `pid:[9${pid}]` : 'pid:[1]', net: isRenderer ? 'net:[900]' : 'net:[2]', user: isRenderer ? 'user:[901]' : 'user:[3]', mnt: 'mnt:[4]', ...(namespaces ?? {}) };
    fs.mkdirSync(path.join(directory, 'ns'));
    for (const [name, target] of Object.entries(links)) if (target !== false) fs.symlinkSync(target, path.join(directory, 'ns', name));
    // filters null: a kernel that does not name Seccomp_filters
    fs.writeFileSync(path.join(directory, 'status'), `Name:\tchrome\nState:\tS (sleeping)\nPid:\t${pid}\nPPid:\t${parentPid}\nSeccomp:\t${seccomp}\n${filters === null ? '' : `Seccomp_filters:\t${filters}\n`}`);
    fs.writeFileSync(path.join(directory, 'cmdline'), joined ? `${argv.join(' ')}\0\0\0` : `${argv.join('\0')}\0`);
  }
  return procRoot;
};

const CHROME = '/opt/google/chrome/chrome';
const NODE_PID = 1;

/** A Chrome tree as Patchright starts it: browser, two zygotes, a renderer, a utility process, the crash handler. */
const chromeTree = ({ noSandbox, rendererSeccomp, utilityNoSandbox = noSandbox }) => {
  const sandboxSwitch = noSandbox ? ['--no-sandbox'] : [];
  return [
    { pid: NODE_PID, parentPid: 0, seccomp: 0, argv: ['node', 'server.mjs'] },
    { pid: 100, parentPid: NODE_PID, seccomp: 0, argv: [CHROME, '--disable-quic', ...sandboxSwitch, '--user-data-dir=/tmp/p', '--remote-debugging-pipe', '--no-startup-window'] },
    { pid: 101, parentPid: 100, seccomp: 0, argv: ['/opt/google/chrome/chrome_crashpad_handler', '--monitor-self', '--database=/tmp/c'] },
    { pid: 102, parentPid: 100, seccomp: 0, argv: [CHROME, '--type=zygote', '--no-zygote-sandbox', ...sandboxSwitch] },
    { pid: 103, parentPid: 100, seccomp: 0, argv: [CHROME, '--type=zygote', ...sandboxSwitch] },
    { pid: 104, parentPid: 103, seccomp: rendererSeccomp, argv: [CHROME, '--type=renderer', ...sandboxSwitch, '--lang=de-DE'], joined: true },
    { pid: 105, parentPid: 100, seccomp: 0, argv: [CHROME, '--type=utility', '--utility-sub-type=network.mojom.NetworkService', ...(utilityNoSandbox ? ['--no-sandbox'] : [])] },
    // another program of the pod (Xvfb), never part of the tree
    { pid: 200, parentPid: 0, seccomp: 0, argv: ['Xvfb', ':99', '--no-sandbox'] },
  ];
};

test('launch options: chromiumSandbox follows the setting; with it on no --no-sandbox reaches Chrome, not even from Patchright\'s default switches', () => {
  const on = chromeLaunchOptions({ sandbox: true, headless: false });
  const off = chromeLaunchOptions({ sandbox: false, headless: false });
  assert.equal(on.chromiumSandbox, true);
  assert.equal(off.chromiumSandbox, false);
  assert.ok(!on.args.includes('--no-sandbox'));
  assert.ok(off.args.includes('--no-sandbox'));
  assert.equal('ignoreDefaultArgs' in on || 'ignoreAllDefaultArgs' in on, false, 'the default switches stay as the library computes them');
  assert.equal(on.channel, 'chrome');

  // the switches Patchright itself puts before ours (its server-side Chromium type, as in a real launch)
  const patchrightChromium = chromium._connection.toImpl(chromium);
  assert.equal(typeof patchrightChromium._innerDefaultArgs, 'function', 'Patchright moved its default switches: check chromiumSandbox again');
  const effectiveOn = patchrightChromium._innerDefaultArgs(on);
  const effectiveOff = patchrightChromium._innerDefaultArgs(off);
  assert.ok(!effectiveOn.includes('--no-sandbox'), effectiveOn.join(' '));
  assert.ok(effectiveOff.includes('--no-sandbox'));
  // the defect of 1.0.3: our switches without --no-sandbox, but no chromiumSandbox — Patchright adds it itself
  const { chromiumSandbox, ...withoutOption } = on;
  assert.equal(chromiumSandbox, true);
  assert.ok(patchrightChromium._innerDefaultArgs(withoutOption).includes('--no-sandbox'));
});

test('sandbox state: the switches of a rewritten command line, --no-zygote-sandbox is no --no-sandbox', () => {
  assert.deepEqual(splitCommandLine(`${CHROME} --type=renderer --no-sandbox --lang=de-DE\0\0`), [CHROME, '--type=renderer', '--no-sandbox', '--lang=de-DE']);
  assert.deepEqual(splitCommandLine(`${CHROME}\0--type=zygote\0--no-zygote-sandbox\0`), [CHROME, '--type=zygote', '--no-zygote-sandbox']);
});

test('sandbox state from /proc: no --no-sandbox and renderers under seccomp-bpf (Seccomp: 2) is on', () => {
  const procRoot = writeFakeProc(chromeTree({ noSandbox: false, rendererSeccomp: 2 }));
  try {
    const tree = readChromeProcessTree({ rootPids: [100], procRoot });
    assert.deepEqual(tree.map(entry => [entry.pid, entry.type]).sort((a, b) => a[0] - b[0]), [[100, 'browser'], [102, 'zygote'], [103, 'zygote'], [104, 'renderer'], [105, 'utility']], 'the crash handler, node and Xvfb are no part of it');
    const verdict = judgeChromeSandbox(tree);
    assert.equal(verdict.state, 'on');
    assert.deepEqual(verdict.reasons, []);
    assert.equal(tree.find(entry => entry.pid === 102).noSandbox, false, '--no-zygote-sandbox does not count');
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

test('sandbox state from /proc: --no-sandbox everywhere and Seccomp: 0 is off (what 1.0.3 ran under RENDER_CHROME_SANDBOX=1)', () => {
  const procRoot = writeFakeProc(chromeTree({ noSandbox: true, rendererSeccomp: 0 }));
  try {
    const verdict = judgeChromeSandbox(readChromeProcessTree({ rootPids: [100], procRoot }));
    assert.equal(verdict.state, 'off');
    assert.match(verdict.reasons.join(' '), /--no-sandbox on 5 of 5 Chrome processes/);
    assert.match(verdict.reasons.join(' '), /renderer 104 runs with Seccomp: 0/);
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

test('sandbox state from /proc: everything between is a mismatch, never on', () => {
  const cases = [
    { name: 'no --no-sandbox, but the renderer without seccomp-bpf', tree: chromeTree({ noSandbox: false, rendererSeccomp: 0 }), reason: /renderer 104 runs with Seccomp: 0/ },
    { name: '--no-sandbox on one child only', tree: chromeTree({ noSandbox: false, rendererSeccomp: 2, utilityNoSandbox: true }), reason: /--no-sandbox on 1 of 5 Chrome processes \(utility 105\)/ },
    { name: 'no renderer to judge', tree: chromeTree({ noSandbox: false, rendererSeccomp: 2 }).filter(entry => entry.pid !== 104), reason: /no renderer process/ },
  ];
  for (const { name, tree, reason } of cases) {
    const procRoot = writeFakeProc(tree);
    try {
      const verdict = judgeChromeSandbox(readChromeProcessTree({ rootPids: [100], procRoot }));
      assert.equal(verdict.state, 'mismatch', name);
      assert.match(verdict.reasons.join(' '), reason, name);
    } finally {
      fs.rmSync(procRoot, { recursive: true, force: true });
    }
  }
  assert.equal(judgeChromeSandbox(null).state, 'unknown', 'no /proc (not Linux)');
  assert.equal(judgeChromeSandbox([]).state, 'unknown', 'no browser process found');
  assert.equal(readChromeProcessTree({ rootPids: [100], procRoot: path.join(os.tmpdir(), 'no-such-proc-root') }), null);
});

test('sandbox state: the browser process by the driver\'s pid, else the child of this node process on Playwright\'s pipe', () => {
  const procRoot = writeFakeProc(chromeTree({ noSandbox: false, rendererSeccomp: 2 }));
  try {
    const driven = { _connection: { toImpl: () => ({ options: { browserProcess: { process: { pid: 4242 } } } }) } };
    assert.deepEqual(findChromeBrowserPids({ browser: driven, procRoot, parentPid: NODE_PID }), [4242]);
    assert.deepEqual(findChromeBrowserPids({ browser: {}, procRoot, parentPid: NODE_PID }), [100], 'no zygote, renderer or crash handler');
    assert.deepEqual(findChromeBrowserPids({ browser: {}, procRoot, parentPid: 999 }), []);
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

test('start: the setting asks for the sandbox but the processes run without it — the launch fails with the cause and Chrome is closed', async () => {
  const launched = [];
  const launch = async options => {
    const browser = { options, closed: false, close: async () => { browser.closed = true; } };
    launched.push(browser);
    return browser;
  };
  for (const state of ['off', 'mismatch', 'unknown']) {
    await assert.rejects(
      launchChrome({ sandbox: true, headless: true, launch, inspectSandbox: async () => ({ state, reasons: [`reason of ${state}`] }) }),
      new RegExp(`started without its sandbox although RENDER_CHROME_SANDBOX=1 \\(state read from its processes: ${state}; reason of ${state}\\)`),
    );
    assert.equal(launched.at(-1).closed, true, `${state}: the Chrome that runs without its sandbox is closed`);
    assert.equal(launched.at(-1).options.chromiumSandbox, true);
  }
  // a check that throws counts as unknown: never on
  await assert.rejects(launchChrome({ sandbox: true, headless: true, launch, inspectSandbox: async () => { throw new Error('proc gone'); } }), /state read from its processes: unknown; the Chrome processes could not be read: proc gone/);

  const sandboxed = await launchChrome({ sandbox: true, headless: true, launch, inspectSandbox: async () => ({ state: 'on', reasons: [] }) });
  assert.deepEqual(chromeSandboxStateOf(sandboxed), { state: 'on', reasons: [], rootPids: [] });
  assert.equal(sandboxed.closed, false);
  // setting off: Chrome runs, the state read is what health and metric report
  const unsandboxed = await launchChrome({ sandbox: false, headless: true, launch, inspectSandbox: async () => ({ state: 'off', reasons: ['--no-sandbox'] }) });
  assert.equal(chromeSandboxStateOf(unsandboxed).state, 'off');
  assert.equal(unsandboxed.options.chromiumSandbox, false);
  // every launch is judged again (a Chrome started again gets its own state)
  const again = await launchChrome({ sandbox: true, headless: true, launch, inspectSandbox: async () => ({ state: 'on', reasons: [] }) });
  assert.notEqual(again, sandboxed);
  assert.equal(chromeSandboxStateOf(again).state, 'on');
  assert.equal(chromeSandboxStateOf(null), null);
});

/**
 * The same tree under a container runtime's seccomp profile (Docker's default, Kubernetes' RuntimeDefault): every
 * process of the container carries its filter (Seccomp: 2, Seccomp_filters: 1); Chrome's own filter adds one more.
 */
const containerFilteredTree = ({ noSandbox, rendererFilters, withFilterCounts = true }) => chromeTree({ noSandbox, rendererSeccomp: 2 })
  .map(entry => ({ ...entry, seccomp: 2, filters: withFilterCounts ? (entry.pid === 104 ? rendererFilters : 1) : null }));

test('sandbox state under a container seccomp profile: Seccomp 2 alone is the runtime\'s, only a filter of the renderer\'s own counts', () => {
  const cases = [
    // measured: RENDER_CHROME_SANDBOX=0 under Docker's default profile, every process Seccomp 2 / 1 filter
    { name: '--no-sandbox everywhere, renderer only under the runtime\'s filter', tree: containerFilteredTree({ noSandbox: true, rendererFilters: 1 }), state: 'off', reason: /renderer 104 runs with Seccomp: 2 but no filter of its own \(Seccomp_filters 1, the browser process: Seccomp 2, Seccomp_filters 1/ },
    { name: 'no --no-sandbox, renderer only under the runtime\'s filter', tree: containerFilteredTree({ noSandbox: false, rendererFilters: 1 }), state: 'mismatch', reason: /no filter of its own/ },
    { name: 'no --no-sandbox, Chrome\'s filter on top of the runtime\'s', tree: containerFilteredTree({ noSandbox: false, rendererFilters: 2 }), state: 'on', reason: null },
    { name: 'a kernel without Seccomp_filters under a runtime filter: cannot be told apart, never on', tree: containerFilteredTree({ noSandbox: false, rendererFilters: 2, withFilterCounts: false }), state: 'mismatch', reason: /Seccomp_filters unnamed/ },
    // gVisor names no Seccomp_filters, and current runsc loads the pod's seccomp profile inside the sandbox
    // (--oci-seccomp on): the reason names the host step instead of leaving a crash loop unexplained
    { name: 'gVisor with the pod\'s seccomp profile loaded inside: the reason names the host step', tree: containerFilteredTree({ noSandbox: false, rendererFilters: 2, withFilterCounts: false }), state: 'mismatch', reason: /cannot be told apart.*runsc --oci-seccomp=false.*seccompProfile Unconfined/ },
    // gVisor without a profile inside (the browser process outside any filter): Chrome's filter is the only one
    { name: 'gVisor without a profile inside: the renderer\'s Seccomp 2 is Chrome\'s own', tree: chromeTree({ noSandbox: false, rendererSeccomp: 2 }).map(entry => ({ ...entry, filters: null })), state: 'on', reason: null },
  ];
  for (const { name, tree, state, reason } of cases) {
    const procRoot = writeFakeProc(tree);
    try {
      const verdict = judgeChromeSandbox(readChromeProcessTree({ rootPids: [100], procRoot }), { rootPids: [100] });
      assert.equal(verdict.state, state, name);
      if (reason) assert.match(verdict.reasons.join(' '), reason, name);
    } finally {
      fs.rmSync(procRoot, { recursive: true, force: true });
    }
  }
  // without a browser process in the tree no renderer counts (nothing to compare with)
  const procRoot = writeFakeProc(chromeTree({ noSandbox: false, rendererSeccomp: 2 }));
  try {
    const verdict = judgeChromeSandbox(readChromeProcessTree({ rootPids: [100], procRoot }).filter(entry => entry.pid !== 100), { rootPids: [100] });
    assert.equal(verdict.state, 'mismatch');
    assert.match(verdict.reasons.join(' '), /browser process itself was not read/);
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

test('later processes: --no-sandbox at once, a renderer without its own filter in two reads in a row, /proc gone', () => {
  const sandboxed = chromeTree({ noSandbox: false, rendererSeccomp: 2 });
  let procRoot = writeFakeProc(sandboxed);
  try {
    assert.deepEqual(readSandboxViolations({ rootPids: [100], procRoot }).violations, []);
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
  // a new renderer that has not set its filter yet: a suspect first, a violation only when the next read still sees it so
  procRoot = writeFakeProc([...sandboxed, { pid: 106, parentPid: 103, seccomp: 0, argv: [CHROME, '--type=renderer'], joined: true }]);
  try {
    const first = readSandboxViolations({ rootPids: [100], procRoot });
    assert.deepEqual(first.violations, []);
    assert.deepEqual([...first.suspects], [106]);
    const second = readSandboxViolations({ rootPids: [100], procRoot, suspects: first.suspects });
    assert.deepEqual(second.violations, ['renderer 106 runs with Seccomp: 0']);
    // a suspect that set its filter in between is no violation
    assert.deepEqual(readSandboxViolations({ rootPids: [100], procRoot, suspects: new Set([104]) }).violations, []);
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
  procRoot = writeFakeProc([...sandboxed, { pid: 107, parentPid: 100, seccomp: 0, argv: [CHROME, '--type=utility', '--no-sandbox'] }]);
  try {
    assert.deepEqual(readSandboxViolations({ rootPids: [100], procRoot }).violations, ['--no-sandbox on utility 107']);
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
  assert.match(readSandboxViolations({ rootPids: [100], procRoot: path.join(os.tmpdir(), 'no-such-proc-root') }).violations.join(' '), /can no longer be read/);
});

test('watch: a Chrome judged on that later runs a process without its sandbox turns mismatch and reports once', async () => {
  const procRoot = writeFakeProc([...chromeTree({ noSandbox: false, rendererSeccomp: 2 }), { pid: 108, parentPid: 100, seccomp: 0, argv: [CHROME, '--type=utility', '--no-sandbox'] }]);
  try {
    const browser = await launchChrome({ sandbox: true, headless: true, launch: async () => ({ close: async () => {} }), inspectSandbox: async () => ({ state: 'on', reasons: [], rootPids: [100] }) });
    const reported = [];
    const stop = watchChromeSandbox(browser, { intervalMs: 10, procRoot, onViolation: reasons => reported.push(reasons) });
    await new Promise(resolve => setTimeout(resolve, 80));
    stop();
    assert.equal(reported.length, 1, 'reported once');
    assert.deepEqual(reported[0], ['--no-sandbox on utility 108']);
    assert.equal(chromeSandboxStateOf(browser).state, 'mismatch');
    // a Chrome not judged on is not watched
    const unsandboxed = await launchChrome({ sandbox: false, headless: true, launch: async () => ({}), inspectSandbox: async () => ({ state: 'off', reasons: [], rootPids: [100] }) });
    const none = [];
    watchChromeSandbox(unsandboxed, { intervalMs: 10, procRoot, onViolation: reasons => none.push(reasons) })();
    assert.deepEqual(none, []);
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

// ---- B-B18: every renderer in namespaces of its own, no switch that starts renderers outside the zygote's sandbox

/** The tree of chromeTree() with the renderer changed. */
const treeWithRenderer = (change, browserArgs = []) => chromeTree({ noSandbox: false, rendererSeccomp: 2 }).map(entry => {
  if (entry.pid === 104) return { ...entry, ...change };
  if (entry.pid === 100) return { ...entry, argv: [...entry.argv, ...browserArgs] };
  return entry;
});

test('B-B18: forbidden switches are found with or without a value; --no-zygote-sandbox is none', () => {
  assert.deepEqual(findForbiddenSandboxSwitches([CHROME, '--renderer-cmd-prefix=env', '--no-zygote-sandbox']), ['--renderer-cmd-prefix']);
  assert.deepEqual(findForbiddenSandboxSwitches([CHROME, '--single-process', '--no-zygote', '--no-sandbox']), ['--no-sandbox', '--no-zygote', '--single-process']);
  assert.deepEqual(findForbiddenSandboxSwitches([CHROME, '--type=zygote', '--no-zygote-sandbox']), []);
});

test('B-B18: a renderer sharing the pid, net or user namespace of the browser process, or one whose namespaces are unreadable, is never on', () => {
  const sandboxed = writeFakeProc(treeWithRenderer({}));
  try {
    assert.equal(judgeChromeSandbox(readChromeProcessTree({ rootPids: [100], procRoot: sandboxed }), { rootPids: [100] }).state, 'on');
  } finally {
    fs.rmSync(sandboxed, { recursive: true, force: true });
  }
  for (const [namespaces, expected] of [
    [{ net: 'net:[2]' }, /net namespace shared with the browser process/],
    [{ pid: 'pid:[1]' }, /pid namespace shared/],
    [{ user: 'user:[3]' }, /user namespace shared/],
    [{ user: false }, /user namespace unreadable/],
  ]) {
    const procRoot = writeFakeProc(treeWithRenderer({ namespaces }));
    try {
      const verdict = judgeChromeSandbox(readChromeProcessTree({ rootPids: [100], procRoot }), { rootPids: [100] });
      assert.equal(verdict.state, 'mismatch', JSON.stringify(namespaces));
      assert.match(verdict.reasons.join('; '), expected);
    } finally {
      fs.rmSync(procRoot, { recursive: true, force: true });
    }
  }
});

test('B-B18 mutations: --renderer-cmd-prefix, --no-zygote or --single-process on the browser process is never on, and a launch asking for the sandbox fails', async () => {
  for (const mutation of ['--renderer-cmd-prefix=env', '--no-zygote', '--single-process']) {
    const procRoot = writeFakeProc(treeWithRenderer({}, [mutation]));
    try {
      const verdict = judgeChromeSandbox(readChromeProcessTree({ rootPids: [100], procRoot }), { rootPids: [100] });
      assert.equal(verdict.state, 'mismatch', mutation);
      assert.match(verdict.reasons.join('; '), new RegExp(`${mutation.split('=')[0]} on browser 100`));
      const closed = [];
      await assert.rejects(launchChrome({
        sandbox: true,
        launch: async () => ({ close: async () => { closed.push(mutation); } }),
        inspectSandbox: async () => ({ ...verdict, rootPids: [100] }),
      }), /started without its sandbox/);
      assert.deepEqual(closed, [mutation], 'Chrome is closed');
    } finally {
      fs.rmSync(procRoot, { recursive: true, force: true });
    }
  }
});

test('B-B18 later processes: a renderer sharing the net namespace in two reads in a row is a violation and names its pid as offender', () => {
  const procRoot = writeFakeProc(treeWithRenderer({ namespaces: { net: 'net:[2]' } }));
  try {
    const first = readSandboxViolations({ rootPids: [100], procRoot });
    assert.deepEqual(first.violations, [], 'one read is no proof (a renderer just forked)');
    const second = readSandboxViolations({ rootPids: [100], procRoot, suspects: first.suspects });
    assert.match(second.violations.join('; '), /renderer 104 .*net namespace shared/);
    assert.deepEqual(second.offenders, [104]);
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

// ---- unreadable processes and normalised switches (review of 1.1.0)

/** Makes one file of a fake process unreadable without the process being gone (a directory: EISDIR, also as root). */
const makeUnreadable = (procRoot, pid, file) => {
  fs.rmSync(path.join(procRoot, String(pid), file));
  fs.mkdirSync(path.join(procRoot, String(pid), file));
};

test('an unreadable process is no exit: an extra renderer whose cmdline cannot be read keeps the start check from on', () => {
  const procRoot = writeFakeProc([...chromeTree({ noSandbox: false, rendererSeccomp: 2 }), { pid: 109, parentPid: 103, seccomp: 0, argv: [CHROME, '--type=renderer'], joined: true }]);
  try {
    makeUnreadable(procRoot, 109, 'cmdline');
    const tree = readChromeProcessTree({ rootPids: [100], procRoot });
    const entry = tree.find(item => item.pid === 109);
    assert.ok(entry, 'the unreadable renderer stays in the tree');
    assert.equal(entry.unreadable, 'EISDIR');
    assert.equal(entry.parentPid, 103);
    const verdict = judgeChromeSandbox(tree, { rootPids: [100] });
    assert.equal(verdict.state, 'unknown');
    assert.match(verdict.reasons.join(' '), /process 109 \(child of 103\) could not be read \(EISDIR\): the check is incomplete/);
    // the watch: a violation at once, the unreadable Chrome child is an offender
    const read = readSandboxViolations({ rootPids: [100], procRoot });
    assert.match(read.violations.join(' '), /process 109 .*incomplete/);
    assert.deepEqual(read.offenders, [109]);
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

test('an unreadable status (parent unknown) is never on either; a process that exited (ENOENT) drops out', () => {
  const procRoot = writeFakeProc([...chromeTree({ noSandbox: false, rendererSeccomp: 2 }), { pid: 110, parentPid: 103, seccomp: 0, argv: [CHROME, '--type=renderer'] }]);
  try {
    makeUnreadable(procRoot, 110, 'status');
    const tree = readChromeProcessTree({ rootPids: [100], procRoot });
    assert.equal(tree.find(item => item.pid === 110)?.parentPid, null);
    assert.equal(judgeChromeSandbox(tree, { rootPids: [100] }).state, 'unknown');
    const read = readSandboxViolations({ rootPids: [100], procRoot });
    assert.match(read.violations.join(' '), /process 110 \(parent unknown\)/);
    assert.deepEqual(read.offenders, [], 'a process of unknown parent is never killed (it may be no Chrome process)');
    // the same process gone: no entry, the rest judged as before
    fs.rmSync(path.join(procRoot, '110'), { recursive: true, force: true });
    assert.equal(judgeChromeSandbox(readChromeProcessTree({ rootPids: [100], procRoot }), { rootPids: [100] }).state, 'on');
    assert.deepEqual(readSandboxViolations({ rootPids: [100], procRoot }).violations, []);
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

test('a browser process that becomes unreadable is a violation of the watch; one that exited is none', () => {
  const procRoot = writeFakeProc(chromeTree({ noSandbox: false, rendererSeccomp: 2 }));
  try {
    makeUnreadable(procRoot, 100, 'cmdline');
    const read = readSandboxViolations({ rootPids: [100], procRoot });
    assert.match(read.violations.join(' '), /process 100 .*could not be read/);
    assert.deepEqual(read.offenders, [], 'the browser process itself is not killed by pid (the server exits)');
    assert.equal(judgeChromeSandbox(readChromeProcessTree({ rootPids: [100], procRoot }), { rootPids: [100] }).state, 'unknown');
    fs.rmSync(path.join(procRoot, '100'), { recursive: true, force: true });
    assert.deepEqual(readSandboxViolations({ rootPids: [100], procRoot }).violations, []);
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

test('watch: an unreadable renderer turns the state mismatch and reports it', async () => {
  const procRoot = writeFakeProc([...chromeTree({ noSandbox: false, rendererSeccomp: 2 }), { pid: 111, parentPid: 103, seccomp: 0, argv: [CHROME, '--type=renderer'] }]);
  try {
    makeUnreadable(procRoot, 111, 'cmdline');
    const browser = await launchChrome({ sandbox: true, headless: true, launch: async () => ({ close: async () => {} }), inspectSandbox: async () => ({ state: 'on', reasons: [], rootPids: [100] }) });
    const reported = [];
    const stop = watchChromeSandbox(browser, { intervalMs: 10, procRoot, onViolation: (reasons, offenders) => reported.push({ reasons, offenders }) });
    await new Promise(resolve => setTimeout(resolve, 60));
    stop();
    assert.equal(reported.length, 1);
    assert.deepEqual(reported[0].offenders, [111]);
    assert.notEqual(chromeSandboxStateOf(browser).state, 'on', 'readiness reads the state: not ready');
  } finally {
    fs.rmSync(procRoot, { recursive: true, force: true });
  }
});

test('one normalised switch list: --no-sandbox=1 and -no-sandbox count, also on a utility process, in the start check and the watch', () => {
  assert.deepEqual(findForbiddenSandboxSwitches([CHROME, '--no-sandbox=1']), ['--no-sandbox']);
  assert.deepEqual(findForbiddenSandboxSwitches([CHROME, '-no-sandbox']), ['--no-sandbox']);
  assert.deepEqual(findForbiddenSandboxSwitches([CHROME, '--', '--no-sandbox']), [], 'after -- nothing is a switch');
  assert.deepEqual(findForbiddenSandboxSwitches([CHROME, '--no-zygote-sandbox=1']), []);
  for (const variant of ['--no-sandbox=1', '-no-sandbox', '--no-sandbox=']) {
    const procRoot = writeFakeProc([...chromeTree({ noSandbox: false, rendererSeccomp: 2 }), { pid: 112, parentPid: 100, seccomp: 0, argv: [CHROME, '--type=utility', variant] }]);
    try {
      const tree = readChromeProcessTree({ rootPids: [100], procRoot });
      assert.equal(tree.find(entry => entry.pid === 112).noSandbox, true, variant);
      const verdict = judgeChromeSandbox(tree, { rootPids: [100] });
      assert.equal(verdict.state, 'mismatch', variant);
      assert.match(verdict.reasons.join(' '), /--no-sandbox on 1 of \d+ Chrome processes \(utility 112\)/, variant);
      assert.deepEqual(readSandboxViolations({ rootPids: [100], procRoot }).violations, ['--no-sandbox on utility 112'], variant);
    } finally {
      fs.rmSync(procRoot, { recursive: true, force: true });
    }
  }
});

test('GPU and utility sandbox switches are forbidden: --disable-gpu-sandbox, --utility-cmd-prefix, --gpu-launcher, --allow-sandbox-debugging', () => {
  for (const [switchToken, type] of [['--disable-gpu-sandbox', 'gpu-process'], ['--utility-cmd-prefix=strace', 'utility'], ['--gpu-launcher=gdb', 'gpu-process'], ['--allow-sandbox-debugging', 'browser']]) {
    const name = switchToken.split('=')[0];
    const tree = type === 'browser'
      ? treeWithRenderer({}, [switchToken])
      : [...chromeTree({ noSandbox: false, rendererSeccomp: 2 }), { pid: 113, parentPid: 100, seccomp: 0, argv: [CHROME, `--type=${type}`, switchToken] }];
    const procRoot = writeFakeProc(tree);
    try {
      const verdict = judgeChromeSandbox(readChromeProcessTree({ rootPids: [100], procRoot }), { rootPids: [100] });
      assert.equal(verdict.state, 'mismatch', switchToken);
      assert.match(verdict.reasons.join('; '), new RegExp(name), switchToken);
      assert.match(readSandboxViolations({ rootPids: [100], procRoot }).violations.join('; '), new RegExp(name), switchToken);
    } finally {
      fs.rmSync(procRoot, { recursive: true, force: true });
    }
  }
  // none of them is in the switches the renderer launches Chrome with, nor in the library's own default switches
  const patchrightChromium = chromium._connection.toImpl(chromium);
  const effective = patchrightChromium._innerDefaultArgs(chromeLaunchOptions({ sandbox: true, headless: false }));
  assert.deepEqual(findForbiddenSandboxSwitches(effective), []);
});
