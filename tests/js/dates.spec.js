import { describe, it, expect, afterEach } from 'vitest'
import { formatDate, formatDateTime, formatDateTimeShort, toDateInputValue } from '../../src/utils/dates.js'

// 2026-12-14 11:25 UTC — Mittagszeit, damit keine Zeitzone das Datum kippt
const TS = Date.UTC(2026, 11, 14, 11, 25) / 1000

describe('utils/dates', () => {
  afterEach(() => { delete globalThis.__srTestLocale })

  it('formatiert nach deutschem Gebietsschema', () => {
    globalThis.__srTestLocale = 'de-DE'
    expect(formatDate(TS)).toBe('14.12.2026')
    expect(formatDateTimeShort(TS)).toMatch(/^14\.12\.26, \d{2}:\d{2}$/)
    expect(formatDateTime(TS)).toMatch(/^14\.12\.2026 \d{2}:\d{2}$/)
  })

  it('formatiert nach US-Gebietsschema', () => {
    globalThis.__srTestLocale = 'en-US'
    expect(formatDate(TS)).toBe('12/14/2026')
    expect(formatDateTimeShort(TS)).toMatch(/^12\/14\/26, \d{2}:\d{2}\s?[AP]M$/)
    expect(formatDateTime(TS)).toMatch(/^12\/14\/2026 \d{2}:\d{2}\s?[AP]M$/)
  })

  it('fällt bei ungültigem Locale-Tag auf den Browser-Default zurück statt zu werfen', () => {
    globalThis.__srTestLocale = 'sr@latin'
    expect(() => formatDate(TS)).not.toThrow()
    expect(formatDate(TS)).toBe(new Date(TS * 1000).toLocaleDateString())
  })

  it('liefert leeren String ohne Zeitstempel', () => {
    expect(formatDate(0)).toBe('')
    expect(formatDateTime(null)).toBe('')
    expect(formatDateTimeShort(undefined)).toBe('')
  })

  it('toDateInputValue nutzt das lokale Datum, nicht UTC', () => {
    // 23:59 lokal in New York ist in UTC schon der nächste Tag
    expect(toDateInputValue(new Date('2026-12-14T23:59:59'))).toBe('2026-12-14')
    expect(toDateInputValue(new Date('2027-01-05T00:00:00'))).toBe('2027-01-05')
  })
})
