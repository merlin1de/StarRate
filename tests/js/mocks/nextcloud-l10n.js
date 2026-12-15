// Mock für @nextcloud/l10n
// Escaped Platzhalter wie die echte Bibliothek (Default escape: true) — sonst fällt
// Doppel-Escaping in Vue-Templates ({{ }} escaped selbst) in den Tests nicht auf.
const escapeHTML = (s) => String(s)
  .replace(/&/g, '&amp;')
  .replace(/</g, '&lt;')
  .replace(/>/g, '&gt;')
  .replace(/"/g, '&quot;')
  .replace(/'/g, '&#039;')

export const t = (app, str, vars = {}, optionsOrNumber, options) => {
  const opts = (typeof options === 'object' && options)
    || (typeof optionsOrNumber === 'object' && optionsOrNumber)
    || {}
  const esc = opts.escape === false ? String : escapeHTML
  let result = str
  Object.entries(vars ?? {}).forEach(([k, v]) => {
    result = result.replace(new RegExp(`\\{${k}\\}`, 'g'), () => esc(v))
  })
  return result
}

export const n = (app, singular, plural, count, ...args) => {
  const str = count === 1 ? singular : plural
  return str.replace('%n', count)
}

export default { t, n }
