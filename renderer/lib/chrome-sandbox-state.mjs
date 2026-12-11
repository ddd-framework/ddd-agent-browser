// The sandbox state Chrome really runs with, read from its processes (Linux `/proc`), not from the setting. A launch
// option that is missing (Playwright adds `--no-sandbox` by itself unless `chromiumSandbox: true`) would otherwise
// leave the setting saying "on" while every Chrome process runs without its sandbox. Read once after the launch with a
// probe page (inspectChromeSandbox()), then again on a timer for the processes Chrome starts later
// (readSandboxViolations()).
import fs from 'node:fs';
import path from 'node:path';

export const SANDBOX_ON = 'on';
export const SANDBOX_OFF = 'off';
export const SANDBOX_MISMATCH = 'mismatch';
export const SANDBOX_UNKNOWN = 'unknown';

/** `Seccomp:` in /proc/<pid>/status: 0 none, 1 strict, 2 filter (Chrome's seccomp-bpf sandbox). */
export const SECCOMP_FILTER = 2;

/** The errors of a /proc read that prove the process is gone; any other error leaves its state unknown. */
export const PROCESS_GONE_ERROR_CODES = ['ENOENT', 'ESRCH'];

/** @returns {boolean} whether a read error proves the process exited */
export const isProcessGoneError = error => PROCESS_GONE_ERROR_CODES.includes(error?.code);

const readText = file => {
  try {
    return fs.readFileSync(file, 'utf8');
  } catch {
    return null;
  }
};

/**
 * @returns {{text: string|null, gone: boolean, error: string|null}} `gone` only for ENOENT / ESRCH; any other failure
 *   is an `error` (the process may still run, its state is not known)
 */
const readProcText = file => {
  try {
    return { text: fs.readFileSync(file, 'utf8'), gone: false, error: null };
  } catch (error) {
    if (isProcessGoneError(error)) return { text: null, gone: true, error: null };
    return { text: null, gone: false, error: String(error?.code ?? error?.message ?? error) };
  }
};

/**
 * The switches of a process. Chrome rewrites the command line of its zygote children into one space-joined string
 * (setproctitle), so both NUL and blanks separate the switches.
 *
 * @param {string} cmdline The raw content of /proc/<pid>/cmdline
 * @returns {string[]}
 */
export const splitCommandLine = cmdline => cmdline.split(/[\0\s]+/).filter(token => token !== '');

/**
 * Switches no Chrome process may carry while the sandbox counts as on: `--no-sandbox` turns it off,
 * `--renderer-cmd-prefix` starts renderers through a wrapper outside the zygote (so without the zygote's namespace and
 * seccomp sandbox), `--no-zygote` and `--single-process` run renderers without the zygote or inside the browser process,
 * `--disable-gpu-sandbox` runs the GPU process unsandboxed, `--utility-cmd-prefix` and `--gpu-launcher` start utility
 * and GPU processes through a wrapper, `--allow-sandbox-debugging` weakens the sandbox for a debugger.
 * `--no-zygote-sandbox` (the unsandboxed zygote of the GPU process) is none of them.
 */
export const FORBIDDEN_SANDBOX_SWITCHES = [
  '--no-sandbox', '--renderer-cmd-prefix', '--no-zygote', '--single-process',
  '--disable-gpu-sandbox', '--utility-cmd-prefix', '--gpu-launcher', '--allow-sandbox-debugging',
];

/**
 * The switch names of a command line, normalised as Chrome's parser reads them (base::CommandLine on POSIX): a prefix
 * `--` or `-`, the name up to an `=`, any value dropped. `--no-sandbox=1` and `-no-sandbox` are `--no-sandbox`; after a
 * bare `--` nothing is a switch.
 *
 * @param {string[]} switches
 * @returns {string[]} e.g. `['--type', '--no-sandbox']`
 */
export const normalizeSwitchNames = switches => {
  const names = [];
  for (const token of switches) {
    if (token === '--') break;
    if (!token.startsWith('-') || token === '-') continue;
    const name = token.replace(/^--?/, '').split('=')[0];
    if (name !== '') names.push(`--${name}`);
  }
  return names;
};

/**
 * The one list the start check and the watch judge (both read `forbiddenSwitches` of a process).
 *
 * @param {string[]} switches
 * @returns {string[]} the forbidden switches among them (`--renderer-cmd-prefix=env` counts as `--renderer-cmd-prefix`,
 *   `--no-sandbox=1` as `--no-sandbox`)
 */
export const findForbiddenSandboxSwitches = switches => {
  const names = new Set(normalizeSwitchNames(switches));
  return FORBIDDEN_SANDBOX_SWITCHES.filter(forbidden => names.has(forbidden));
};

/** The namespaces a sandboxed renderer must not share with the browser process. */
export const SANDBOX_NAMESPACES = ['pid', 'net', 'user'];

const readLink = file => {
  try {
    return fs.readlinkSync(file);
  } catch {
    return null;
  }
};

const statusField = (status, name) => {
  const match = new RegExp(`^${name}:\\s*(\\S+)`, 'm').exec(status);
  return match ? match[1] : null;
};

/**
 * One process of the tree as read from /proc.
 *
 * `seccompFilters` is `Seccomp_filters` (the number of seccomp filters attached, Linux 5.9 and later), null where the
 * kernel does not name it.
 *
 * `namespaces` are the targets of /proc/<pid>/ns/{pid,net,user,mnt} (`net:[4026534322]`), null each where unreadable
 * (under gVisor small counters such as `pid:[8]`: only compared for equality, never as inode numbers);
 * `forbiddenSwitches` the switches of FORBIDDEN_SANDBOX_SWITCHES the process carries (findForbiddenSandboxSwitches(),
 * normalised), `noSandbox` whether `--no-sandbox` is among them.
 *
 * `unreadable` is set (the error code, e.g. `EACCES`) for a process whose status or command line could not be read
 * although it did not exit: its switches and seccomp state are unknown, so a check that meets one is incomplete. Its
 * `parentPid` is null when even the status was unreadable (where it belongs in the tree is unknown).
 *
 * @typedef {{pid: number, parentPid: number|null, type: string, noSandbox: boolean, forbiddenSwitches: string[], seccomp: number|null, seccompFilters: number|null, namespaces: {pid: string|null, net: string|null, user: string|null, mnt: string|null}, unreadable?: string}} ChromeProcess
 */

const UNREADABLE_NAMESPACES = { pid: null, net: null, user: null, mnt: null };

/**
 * @param {string} procRoot
 * @param {number} pid
 * @returns {ChromeProcess|null} null only when the process is gone (ENOENT / ESRCH); a process that cannot be read for
 *   another reason comes back with `unreadable`
 */
const readProcess = (procRoot, pid) => {
  const statusRead = readProcText(path.join(procRoot, String(pid), 'status'));
  if (statusRead.gone) return null;
  const cmdlineRead = statusRead.error === null ? readProcText(path.join(procRoot, String(pid), 'cmdline')) : { text: null, gone: false, error: null };
  if (cmdlineRead.gone) return null;
  const status = statusRead.text;
  const cmdline = cmdlineRead.text;
  if (status === null || cmdline === null) {
    const knownParentPid = status === null ? Number.NaN : Number.parseInt(statusField(status, 'PPid') ?? '', 10);
    return {
      pid,
      parentPid: Number.isInteger(knownParentPid) ? knownParentPid : null,
      type: 'unreadable',
      noSandbox: false,
      forbiddenSwitches: [],
      namespaces: { ...UNREADABLE_NAMESPACES },
      seccomp: null,
      seccompFilters: null,
      unreadable: statusRead.error ?? cmdlineRead.error ?? 'unknown',
    };
  }
  const switches = splitCommandLine(cmdline);
  const forbiddenSwitches = findForbiddenSandboxSwitches(switches);
  const typeSwitch = switches.find(token => token.startsWith('--type='));
  const parentPid = Number.parseInt(statusField(status, 'PPid') ?? '', 10);
  const seccomp = Number.parseInt(statusField(status, 'Seccomp') ?? '', 10);
  const seccompFilters = Number.parseInt(statusField(status, 'Seccomp_filters') ?? '', 10);
  return {
    pid,
    parentPid: Number.isInteger(parentPid) ? parentPid : null,
    type: typeSwitch ? typeSwitch.slice('--type='.length) : 'browser',
    forbiddenSwitches,
    // derived from the one normalised list: `--no-sandbox=1` counts, `--no-zygote-sandbox` (the unsandboxed zygote for
    // the GPU process) does not
    noSandbox: forbiddenSwitches.includes('--no-sandbox'),
    namespaces: Object.fromEntries(['pid', 'net', 'user', 'mnt'].map(name => [name, readLink(path.join(procRoot, String(pid), 'ns', name))])),
    seccomp: Number.isInteger(seccomp) ? seccomp : null,
    seccompFilters: Number.isInteger(seccompFilters) ? seccompFilters : null,
  };
};

const listPids = procRoot => {
  try {
    return fs.readdirSync(procRoot).filter(name => /^\d+$/.test(name)).map(Number);
  } catch {
    return null;
  }
};

/**
 * The browser processes and all their descendants (zygotes, renderers, utility and GPU processes), by the parent of
 * each process in /proc/<pid>/status. Chrome's crash handler carries no `--type=` of a Chrome child and is left out.
 *
 * Only a process that exited (ENOENT / ESRCH) drops out. One that cannot be read for another reason stays in with
 * `unreadable` (a read error is no exit): inside the tree when its parent is known, and also when even its parent is
 * unknown (it may be a Chrome child) — the verdicts then never say `on`.
 *
 * @param {{rootPids: number[], procRoot?: string}} options
 * @returns {ChromeProcess[]|null} null without a readable /proc (not Linux)
 */
export const readChromeProcessTree = ({ rootPids, procRoot = '/proc' }) => {
  const pids = listPids(procRoot);
  if (pids === null) return null;
  const all = pids.map(pid => readProcess(procRoot, pid)).filter(entry => entry !== null);
  const unplaced = all.filter(entry => entry.unreadable && entry.parentPid === null && !rootPids.includes(entry.pid));
  const childrenOf = new Map();
  for (const entry of all) {
    if (!childrenOf.has(entry.parentPid)) childrenOf.set(entry.parentPid, []);
    childrenOf.get(entry.parentPid).push(entry);
  }
  const tree = [];
  const seen = new Set();
  const queue = all.filter(entry => rootPids.includes(entry.pid));
  while (queue.length > 0) {
    const entry = queue.shift();
    if (seen.has(entry.pid)) continue;
    seen.add(entry.pid);
    if (entry.type !== 'crashpad-handler' && (rootPids.includes(entry.pid) || entry.type !== 'browser')) tree.push(entry);
    queue.push(...(childrenOf.get(entry.pid) ?? []));
  }
  return [...tree, ...unplaced];
};

/** The processes of a tree whose state could not be read (not gone): the check over them is incomplete. */
export const findUnreadableProcesses = processes => (processes ?? []).filter(entry => entry.unreadable);

const describeUnreadable = entry => `process ${entry.pid}${entry.parentPid === null ? ' (parent unknown)' : ` (child of ${entry.parentPid})`} could not be read (${entry.unreadable}): the check is incomplete`;

/**
 * The browser processes of the Chrome a Patchright launch started: its own process id when the in-process driver
 * hands it out, else every child of this node process that Playwright drives over its pipe (a browser process without
 * `--type=`). Camoufox (Firefox, `-juggler-pipe`) is never one of them.
 *
 * @param {{browser: object, procRoot?: string, parentPid?: number}} options
 * @returns {number[]}
 */
export const findChromeBrowserPids = ({ browser, procRoot = '/proc', parentPid = process.pid }) => {
  try {
    const pid = browser?._connection?.toImpl?.(browser)?.options?.browserProcess?.process?.pid;
    if (Number.isInteger(pid)) return [pid];
  } catch {
    // the driver's internals moved: fall back to /proc
  }
  const pids = listPids(procRoot) ?? [];
  return pids.filter(pid => {
    const status = readText(path.join(procRoot, String(pid), 'status'));
    const cmdline = readText(path.join(procRoot, String(pid), 'cmdline'));
    if (status === null || cmdline === null || Number.parseInt(statusField(status, 'PPid') ?? '', 10) !== parentPid) return false;
    const switches = splitCommandLine(cmdline);
    return switches.includes('--remote-debugging-pipe') && !switches.some(token => token.startsWith('--type='));
  });
};

/**
 * Whether a renderer runs under a seccomp-bpf filter of its own (Chrome's), not only under the one of the container.
 * A container runtime's seccomp profile (Docker's default, Kubernetes' RuntimeDefault) puts every process of the
 * container under a filter, so `Seccomp: 2` alone proves nothing: Chrome's filter comes on top, and the renderer has
 * more filters (`Seccomp_filters`) than the browser process it came from. Without that count only a browser process
 * outside any filter (`Seccomp: 0`, as under gVisor, whose host-side filter the container never sees) lets a renderer's
 * `Seccomp: 2` count. Anything else does not count: never on by assumption.
 *
 * @param {ChromeProcess} renderer
 * @param {ChromeProcess|null} browserProcess
 * @returns {boolean}
 */
export const runsUnderOwnSeccompFilter = (renderer, browserProcess) => {
  if (renderer.seccomp !== SECCOMP_FILTER || !browserProcess || browserProcess.seccomp === null) return false;
  if (browserProcess.seccomp === 0) return true;
  if (renderer.seccompFilters === null || browserProcess.seccompFilters === null) return false;
  return renderer.seccompFilters > browserProcess.seccompFilters;
};

/**
 * Why a renderer does not count. Where the kernel names no `Seccomp_filters` (gVisor never does, Linux before 5.9) and
 * the browser process already runs under a filter (a seccomp profile loaded inside the sandbox: runsc's
 * `--oci-seccomp`, on by default in current gVisor releases), Chrome's filter cannot be told apart from the runtime's:
 * the reason names that and the host step, so a pod that ends its start says what to change.
 */
const describeSeccomp = (entry, browserProcess) => {
  if (entry.seccomp !== SECCOMP_FILTER) return `Seccomp: ${entry.seccomp ?? 'unreadable'}`;
  const described = `Seccomp: 2 but no filter of its own (Seccomp_filters ${entry.seccompFilters ?? 'unnamed'}, the browser process: Seccomp ${browserProcess?.seccomp ?? 'unreadable'}, Seccomp_filters ${browserProcess?.seccompFilters ?? 'unnamed'}; the container runtime's filter)`;
  const uncountable = browserProcess?.seccomp === SECCOMP_FILTER && (entry.seccompFilters === null || browserProcess.seccompFilters === null);
  if (!uncountable) return described;
  return `${described}: this kernel names no Seccomp_filters (gVisor never does), so Chrome's filter cannot be told apart from the one the runtime loaded into the container; under gVisor load no seccomp profile inside the sandbox (runsc --oci-seccomp=false, or the pod's seccompProfile Unconfined under the gVisor RuntimeClass)`;
};

/**
 * The namespaces a renderer shares with the browser process, or cannot be read: a renderer in Chrome's namespace sandbox
 * runs in pid, net and user namespaces of its own (the zygote creates them), so its pages see neither the pod's
 * processes nor its network (Xvfb's abstract socket, loopback listeners) and hold no capability of the pod.
 *
 * @param {ChromeProcess} renderer
 * @param {ChromeProcess|null} browserProcess
 * @returns {string[]} e.g. `['net shared with the browser process', 'user unreadable']`, empty when every one differs
 */
export const findSharedRendererNamespaces = (renderer, browserProcess) => SANDBOX_NAMESPACES.flatMap(name => {
  const own = renderer.namespaces?.[name] ?? null;
  const browsers = browserProcess?.namespaces?.[name] ?? null;
  if (own === null || browsers === null) return [`${name} namespace unreadable`];
  return own === browsers ? [`${name} namespace shared with the browser process`] : [];
});

/**
 * Whether a renderer runs sandboxed: a seccomp-bpf filter of its own (runsUnderOwnSeccompFilter()) and pid, net and
 * user namespaces different from the browser process's (findSharedRendererNamespaces()).
 *
 * @param {ChromeProcess} renderer
 * @param {ChromeProcess|null} browserProcess
 * @returns {boolean}
 */
export const runsSandboxed = (renderer, browserProcess) => runsUnderOwnSeccompFilter(renderer, browserProcess)
  && findSharedRendererNamespaces(renderer, browserProcess).length === 0;

/** Why a renderer does not run sandboxed, one text. */
const describeRenderer = (entry, browserProcess) => {
  const parts = [];
  if (!runsUnderOwnSeccompFilter(entry, browserProcess)) parts.push(describeSeccomp(entry, browserProcess));
  parts.push(...findSharedRendererNamespaces(entry, browserProcess));
  return `renderer ${entry.pid} runs with ${parts.join(', ')}`;
};

/**
 * The effective state from the process tree.
 *
 * - `on`: every process of the tree was read, no Chrome process carries a forbidden switch (FORBIDDEN_SANDBOX_SWITCHES,
 *   normalised: `--no-sandbox=1` counts), and every renderer (the zygote's children) runs under a
 *   seccomp-bpf filter of its own (`Seccomp: 2` with more `Seccomp_filters` than the browser process:
 *   runsUnderOwnSeccompFilter()) and in pid, net and user namespaces other than the browser process's
 *   (findSharedRendererNamespaces(); unreadable counts as shared);
 * - `off`: every Chrome process carries `--no-sandbox` and no renderer runs under a filter of its own;
 * - `mismatch`: anything between (a switch on some processes only, no `--no-sandbox` but a renderer without its own
 *   filter, no renderer to judge, no browser process in the tree);
 * - `unknown`: no /proc (not Linux), no browser process found, or a process of the tree (or one whose parent is
 *   unknown) that could not be read although it did not exit: the check is incomplete, never `on`.
 *
 * @param {ChromeProcess[]|null} processes
 * @param {{rootPids?: number[]}} options the browser processes (findChromeBrowserPids()); without them the processes
 *   without `--type=`
 * @returns {{state: string, reasons: string[], processes: ChromeProcess[]}}
 */
export const judgeChromeSandbox = (processes, { rootPids = null } = {}) => {
  if (processes === null) return { state: SANDBOX_UNKNOWN, reasons: ['no /proc to read the Chrome processes from (not Linux)'], processes: [] };
  if (processes.length === 0) return { state: SANDBOX_UNKNOWN, reasons: ['no Chrome browser process found'], processes: [] };
  const unreadable = findUnreadableProcesses(processes);
  const browserProcess = processes.find(entry => !entry.unreadable && (rootPids ? rootPids.includes(entry.pid) : entry.type === 'browser')) ?? null;
  const withoutSandbox = processes.filter(entry => entry.noSandbox);
  const withForbiddenSwitch = processes.filter(entry => (entry.forbiddenSwitches ?? []).some(token => token !== '--no-sandbox'));
  const renderers = processes.filter(entry => entry.type === 'renderer');
  const filtered = renderers.filter(entry => runsUnderOwnSeccompFilter(entry, browserProcess));
  const sandboxed = renderers.filter(entry => runsSandboxed(entry, browserProcess));
  const reasons = unreadable.map(describeUnreadable);
  if (browserProcess === null) reasons.push('the browser process itself was not read');
  if (withoutSandbox.length > 0) reasons.push(`--no-sandbox on ${withoutSandbox.length} of ${processes.length} Chrome processes (${withoutSandbox.map(entry => `${entry.type} ${entry.pid}`).join(', ')})`);
  for (const entry of withForbiddenSwitch) reasons.push(`${entry.forbiddenSwitches.filter(token => token !== '--no-sandbox').join(', ')} on ${entry.type} ${entry.pid} (Chrome processes outside their sandbox)`);
  if (renderers.length === 0) reasons.push('no renderer process to read its seccomp state from');
  for (const entry of renderers) {
    if (!sandboxed.includes(entry)) reasons.push(describeRenderer(entry, browserProcess));
  }
  if (unreadable.length > 0) return { state: SANDBOX_UNKNOWN, reasons, processes };
  if (browserProcess !== null && withoutSandbox.length === 0 && withForbiddenSwitch.length === 0 && renderers.length > 0 && sandboxed.length === renderers.length) return { state: SANDBOX_ON, reasons: [], processes };
  if (withoutSandbox.length === processes.length && filtered.length === 0) return { state: SANDBOX_OFF, reasons, processes };
  return { state: SANDBOX_MISMATCH, reasons, processes };
};

/**
 * Reads the state of a running Chrome. A renderer process exists only with a page: a probe context with one blank page
 * is opened, read and closed (a page process takes a moment to appear: read again for up to `waitMs`). Called after
 * every launch (launchChrome()), so a Chrome started again is judged again.
 *
 * @param {object} browser The launched Patchright browser
 * @param {{procRoot?: string, waitMs?: number}} options
 * @returns {Promise<{state: string, reasons: string[], processes: ChromeProcess[], rootPids: number[]}>}
 */
export const inspectChromeSandbox = async (browser, { procRoot = '/proc', waitMs = 5000 } = {}) => {
  if (listPids(procRoot) === null) return { ...judgeChromeSandbox(null), rootPids: [] };
  const rootPids = findChromeBrowserPids({ browser, procRoot });
  const context = await browser.newContext();
  try {
    await context.newPage();
    const deadline = Date.now() + waitMs;
    for (;;) {
      const verdict = judgeChromeSandbox(readChromeProcessTree({ rootPids, procRoot }), { rootPids });
      // a mismatch may be a page process still starting (seccomp and namespaces come with its start): read again until the deadline
      if (verdict.state === SANDBOX_ON || verdict.state === SANDBOX_OFF || Date.now() >= deadline) return { ...verdict, rootPids };
      await new Promise(resolve => setTimeout(resolve, 200));
    }
  } finally {
    await context.close().catch(() => {});
  }
};

/** How often a Chrome judged `on` is read again for processes it started later (watchChromeSandbox() in chrome.mjs). */
export const SANDBOX_RECHECK_INTERVAL_MS = 30_000;

/**
 * The processes a Chrome judged `on` started later, read again without a probe page: every new renderer, utility or
 * zygote child. A violation: a Chrome process with a forbidden switch (FORBIDDEN_SANDBOX_SWITCHES); a renderer without
 * a filter of its own or sharing a namespace with the browser process in two reads in a row (a renderer just forked
 * from the zygote takes a moment until its filter and its pid namespace are on, so one read alone is no proof); /proc
 * no longer readable; a process of the tree (the browser process included) or one of unknown parent that cannot be read
 * although it did not exit (a read error is no exit: the check is incomplete). `offenders` are the process ids of the
 * violations (the server kills them). A browser process that exited (ENOENT / ESRCH) is no violation here (Chrome's
 * disconnect ends the renderer process). No renderer is no violation either (no page open).
 *
 * @param {{rootPids: number[], procRoot?: string, suspects?: Set<number>}} options suspects: the renderers without
 *   their own filter in the previous read
 * @returns {{violations: string[], offenders: number[], suspects: Set<number>}}
 */
export const readSandboxViolations = ({ rootPids, procRoot = '/proc', suspects = new Set() }) => {
  const processes = readChromeProcessTree({ rootPids, procRoot });
  if (processes === null) return { violations: ['the Chrome processes can no longer be read from /proc'], offenders: [], suspects: new Set() };
  const unreadable = findUnreadableProcesses(processes);
  if (unreadable.length > 0) {
    // a read error is no exit: the check is incomplete. Offenders are only the unreadable processes known to be
    // Chrome's (in the tree below the browser process, never the browser process or one whose parent is unknown)
    return {
      violations: unreadable.map(describeUnreadable),
      offenders: unreadable.filter(entry => entry.parentPid !== null && !rootPids.includes(entry.pid)).map(entry => entry.pid),
      suspects: new Set(),
    };
  }
  const browserProcess = processes.find(entry => rootPids.includes(entry.pid)) ?? null;
  // the browser process gone (its /proc entry answered ENOENT / ESRCH): Chrome's disconnect ends the renderer process
  if (browserProcess === null) return { violations: [], offenders: [], suspects: new Set() };
  const switchOffenders = processes.filter(entry => (entry.forbiddenSwitches ?? []).length > 0);
  const violations = switchOffenders.map(entry => `${entry.forbiddenSwitches.join(', ')} on ${entry.type} ${entry.pid}`);
  const offenders = switchOffenders.map(entry => entry.pid);
  const nextSuspects = new Set();
  for (const entry of processes) {
    if (entry.type !== 'renderer' || runsSandboxed(entry, browserProcess)) continue;
    if (suspects.has(entry.pid)) {
      violations.push(describeRenderer(entry, browserProcess));
      offenders.push(entry.pid);
    } else nextSuspects.add(entry.pid);
  }
  return { violations, offenders: [...new Set(offenders)], suspects: nextSuspects };
};
