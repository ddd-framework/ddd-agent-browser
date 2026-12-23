// Secrets of the renderer from files: `<NAME>_FILE` names a file (a mounted Secret) whose content is the value, so the
// token never sits in the process environment. `<NAME>` itself still works for hosts that set it (the start logs a
// warning naming each one); both at once is a start error; with the egress proxy configured a secret in a variable is
// refused (findDirectSecretVariables()). After the start the renderer removes every secret variable from
// `process.env` (forgetSecretEnvironment()) so no child process it starts inherits them. That does NOT clear
// /proc/<pid>/environ: Linux keeps the environment the process started with there for its whole life, readable by
// every process of the same uid (Chrome's processes included). Only `_FILE` keeps a secret out of it. Chrome gets an
// environment of its own anyway (chromeEnvironment() in chrome.mjs), Xvfb an allowlisted one (docker-entrypoint.sh).
//
// The mounted files themselves (mode 0440, group of the renderer's uid) are readable by every process of that uid,
// Chrome's included: with Chrome's sandbox off, a renderer exploit can read the proxy's base key and sign credentials
// for any context. With the sandbox on the renderers are kept from the file system (seccomp, namespaces, chroot).
import fs from 'node:fs';

/** The suffix of a variable that names a secret's file. */
export const SECRET_FILE_SUFFIX = '_FILE';

/**
 * @param {string} file
 * @param {string} variableName for the error
 * @returns {string} the file's content without a trailing line break
 */
export const readSecretFile = (file, variableName) => {
  let content;
  try {
    content = fs.readFileSync(file, 'utf8');
  } catch (error) {
    throw new Error(`${variableName} names ${JSON.stringify(file)}, which cannot be read: ${error.code ?? error.message}`);
  }
  const value = content.replace(/[\r\n]+$/, '');
  if (value.trim() === '') throw new Error(`${variableName} names ${JSON.stringify(file)}, which is empty`);
  return value;
};

/**
 * The bytes of a secret the renderer shares with the egress proxy, read exactly as the proxy reads its copy
 * (egress-proxy/config.go readSecretFile()): the raw bytes with trailing CR / LF removed, nothing else — no UTF-8
 * decoding (a binary key such as `openssl rand 32` stays the same bytes) and no trimming of blanks. Otherwise the two
 * sides would derive different keys, and every credential would get 407.
 *
 * @param {string} file
 * @param {string} variableName for the error
 * @returns {Buffer}
 * @throws {Error} the file unreadable or empty
 */
export const readSharedSecretFileBytes = (file, variableName) => {
  let content;
  try {
    content = fs.readFileSync(file);
  } catch (error) {
    throw new Error(`${variableName} names ${JSON.stringify(file)}, which cannot be read: ${error.code ?? error.message}`);
  }
  let end = content.length;
  while (end > 0 && (content[end - 1] === 0x0a || content[end - 1] === 0x0d)) end--;
  if (end === 0) throw new Error(`${variableName} names ${JSON.stringify(file)}, which is empty`);
  return content.subarray(0, end);
};

/**
 * A secret from `<name>` or from the file `<name>_FILE`.
 *
 * @param {Record<string, string|undefined>} env
 * @param {string} name e.g. RENDER_PEER_TOKEN
 * @returns {string} the value, '' when neither is set
 * @throws {Error} both set, or the file unreadable or empty
 */
export const secretFromEnvOrFile = (env, name) => {
  const direct = String(env[name] ?? '').trim();
  const file = String(env[`${name}${SECRET_FILE_SUFFIX}`] ?? '').trim();
  if (direct !== '' && file !== '') throw new Error(`set ${name} or ${name}${SECRET_FILE_SUFFIX}, not both`);
  if (file !== '') return readSecretFile(file, `${name}${SECRET_FILE_SUFFIX}`).trim();
  return direct;
};

/**
 * Whether a variable holds a secret or names its file: the caller tokens, the peer and metrics tokens and the egress
 * proxy's key and control token, the own-page token key.
 *
 * @param {string} name
 * @returns {boolean}
 */
export const isSecretVariable = name => /^RENDER_TOKENS_/.test(name)
  || /^(RENDER_PEER_TOKEN|RENDER_METRICS_TOKEN|RENDER_EGRESS_PROXY_KEY|RENDER_EGRESS_PROXY_CONTROL_TOKEN|RENDER_OWN_PAGE_TOKEN_KEY)(_FILE)?$/.test(name);

/**
 * The secret variables set directly (not as `_FILE`): their values stay in /proc/<pid>/environ for the life of the
 * process.
 *
 * @param {Record<string, string|undefined>} env
 * @returns {string[]} the names
 */
export const findDirectSecretVariables = (env = process.env) => Object.keys(env)
  .filter(name => isSecretVariable(name) && !name.endsWith(SECRET_FILE_SUFFIX) && String(env[name] ?? '').trim() !== '');

/**
 * Removes every secret variable from `process.env` once they were read, so no child process inherits them. The
 * process's own /proc/<pid>/environ keeps them (Linux does not rewrite it): only `_FILE` keeps a secret out of there.
 *
 * @param {Record<string, string|undefined>} env
 * @returns {string[]} the names removed
 */
export const forgetSecretEnvironment = (env = process.env) => {
  const removed = Object.keys(env).filter(isSecretVariable);
  for (const name of removed) delete env[name];
  return removed;
};
