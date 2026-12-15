import { getCanonicalLocale } from '@nextcloud/l10n'

/**
 * Datumsformat nach dem Nextcloud-Gebietsschema des Nutzers (Persönliche
 * Einstellungen → Gebietsschema) statt fest 'de-DE' — US-Nutzer sehen 12/14/2026.
 * Ungültige Locale-Tags (z. B. 'sr@latin') fallen auf den Browser-Default zurück,
 * statt einen RangeError zu werfen.
 */
function userLocale() {
  try {
    const locale = getCanonicalLocale()
    return Intl.DateTimeFormat.supportedLocalesOf(locale).length > 0 ? locale : undefined
  } catch {
    return undefined
  }
}

/** Nur Datum, z. B. 14.12.2026 / 12/14/2026. */
export function formatDate(ts) {
  if (!ts) return ''
  return new Date(ts * 1000).toLocaleDateString(userLocale())
}

/** Kompakt mit Uhrzeit, z. B. 14.12.26, 11:25 / 12/14/26, 11:25 AM. */
export function formatDateTimeShort(ts) {
  if (!ts) return ''
  return new Date(ts * 1000).toLocaleString(userLocale(), {
    day: '2-digit', month: '2-digit', year: '2-digit',
    hour: '2-digit', minute: '2-digit',
  })
}

/** Datum + Uhrzeit, z. B. 14.12.2026 11:25 / 12/14/2026 11:25 AM. */
export function formatDateTime(ts) {
  if (!ts) return ''
  const d = new Date(ts * 1000)
  const locale = userLocale()
  return d.toLocaleDateString(locale) + ' ' + d.toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' })
}

/**
 * Wert für <input type="date"> (YYYY-MM-DD) in **lokaler** Zeit.
 * toISOString() rechnet in UTC — in US-Zeitzonen wurde aus „14.12. 23:59 lokal“
 * dadurch der 15.12., und jedes Speichern schob das Ablaufdatum einen Tag weiter.
 */
export function toDateInputValue(date) {
  const pad = (n) => String(n).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}
