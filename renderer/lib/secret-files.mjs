// Secrets of the renderer from files: `<NAME>_FILE` names a file (a mounted Secret) whose content is the value, so the
// token never sits in the process environment, where a child process or a crash report could read it. `<NAME>` itself
// still works for hosts that set it; both at once is a start error. After the start the renderer removes every secret
// variable from its own environment (forgetSecretEnvironment()), and Chrome gets an environment of its own anyway
// (chromeEnvironment() in chrome.mjs).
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
 * proxy's key and control token.
 *
 * @param {string} name
 * @returns {boolean}
 */
export const isSecretVariable = name => /^RENDER_TOKENS_/.test(name)
  || /^(RENDER_PEER_TOKEN|RENDER_METRICS_TOKEN|RENDER_EGRESS_PROXY_KEY|RENDER_EGRESS_PROXY_CONTROL_TOKEN)(_FILE)?$/.test(name);

/**
 * Removes every secret variable from the environment of this process once they were read.
 *
 * @param {Record<string, string|undefined>} env
 * @returns {string[]} the names removed
 */
export const forgetSecretEnvironment = (env = process.env) => {
  const removed = Object.keys(env).filter(isSecretVariable);
  for (const name of removed) delete env[name];
  return removed;
};
