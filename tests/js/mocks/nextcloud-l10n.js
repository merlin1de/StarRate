// Mock für @nextcloud/l10n
// Verhält sich bei Platzhaltern wie die echte Bibliothek: escape-html je Platzhalter
// (Default escape: true) und DOMPurify über das Ergebnis (Default sanitize: true).
// Sonst fällt Doppel-Escaping in Vue-Templates ({{ }} escaped selbst) in den Tests nicht auf.
import DOMPurify from 'dompurify'
import escapeHTML from 'escape-html'

export const t = (app, str, vars, optionsOrNumber, options) => {
  const opts = {
    escape: true,
    sanitize: true,
    ...((typeof options === 'object' && options) || (typeof optionsOrNumber === 'object' && optionsOrNumber) || {}),
  }
  const esc = opts.escape ? escapeHTML : String
  let result = str
  Object.entries(vars ?? {}).forEach(([k, v]) => {
    result = result.replace(new RegExp(`\\{${k}\\}`, 'g'), () => esc(v))
  })
  return opts.sanitize ? DOMPurify.sanitize(result) : result
}

export const n = (app, singular, plural, count, ...args) => {
  const str = count === 1 ? singular : plural
  return str.replace('%n', count)
}

// Tests können das Gebietsschema über globalThis.__srTestLocale umstellen
export const getCanonicalLocale = () => globalThis.__srTestLocale ?? 'de-DE'

export default { t, n }
