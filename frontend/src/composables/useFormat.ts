/**
 * Date helpers for log data. Operators copy timestamps into tickets and
 * searches, so they are always shown with Latin digits in the browser's zone;
 * only relative phrases ("۳ دقیقه پیش") follow the interface language.
 */
const time = new Intl.DateTimeFormat('en-GB', {
  hour: '2-digit',
  minute: '2-digit',
  second: '2-digit',
  hourCycle: 'h23',
})
const day = new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit' })

export function formatTime(value: string | Date | null | undefined): string {
  if (!value) return '—'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? '—' : time.format(date)
}

export function formatDay(value: string | Date | null | undefined): string {
  if (!value) return '—'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? '—' : day.format(date)
}

export function formatDateTime(value: string | Date | null | undefined): string {
  if (!value) return '—'
  return `${formatDay(value)} ${formatTime(value)}`
}
