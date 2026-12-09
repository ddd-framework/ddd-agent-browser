// SVG text that only draws: what a stored or exported SVG may contain.

/**
 * Removes everything executable or loading from an SVG: scripts, event handlers, foreignObject, external references,
 * javascript: URLs and @import. What remains is drawing markup.
 *
 * @param {string} svg
 * @returns {string}
 */
export const sanitizeSvg = svg => {
  let clean = svg
    .replace(/<\?xml[^>]*>/gi, '')
    .replace(/<!DOCTYPE[^>]*>/gi, '')
    .replace(/<script\b[\s\S]*?<\/script\s*>/gi, '')
    .replace(/<script\b[^>]*\/>/gi, '')
    .replace(/<foreignObject\b[\s\S]*?<\/foreignObject\s*>/gi, '')
    .replace(/<(iframe|embed|object|audio|video|animate|set|handler|listener)\b[\s\S]*?(<\/\1\s*>|\/>)/gi, '')
    .replace(/\s+on[a-z]+\s*=\s*("[^"]*"|'[^']*'|[^\s>]+)/gi, '')
    .replace(/\s+(xlink:)?href\s*=\s*("|')\s*(?!#|data:image\/(png|jpeg|gif|webp);)[^"']*\2/gi, '')
    .replace(/@import[^;]*;?/gi, '')
    .replace(/url\(\s*["']?(?!#|data:image\/(png|jpeg|gif|webp);)[^)"']*["']?\s*\)/gi, 'none')
    .replace(/javascript:/gi, '');
  if (!/xmlns=/.test(clean)) clean = clean.replace(/<svg\b/i, '<svg xmlns="http://www.w3.org/2000/svg"');
  return clean.trim();
};
