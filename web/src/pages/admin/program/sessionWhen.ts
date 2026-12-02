/**
 * Where a session stands against the clock, for the programme's list of sessions: held already, running now, later
 * today, or still to come. A cancelled session is none of these.
 */
export type SessionWhen = 'cancelled' | 'done' | 'now' | 'today' | 'upcoming'

type Timed = { starts_at: string; ends_at: string; status: string }

const dayOf = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const midnight = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime()

export function sessionWhen(s: Timed, now: Date): SessionWhen {
  if (s.status === 'cancelled') return 'cancelled'
  const starts = new Date(s.starts_at)
  const ends = new Date(s.ends_at)
  if (s.status === 'completed' || ends.getTime() < now.getTime()) return 'done'
  if (starts.getTime() <= now.getTime()) return 'now'
  return dayOf(starts) === dayOf(now) ? 'today' : 'upcoming'
}

/** Whole days from today to the day the session starts: 0 today, 1 tomorrow, negative for a day gone by. */
export function daysAway(startsAt: string, now: Date): number {
  return Math.round((midnight(new Date(startsAt)) - midnight(now)) / 86_400_000)
}

/** How the list reads as a whole: what is held, what is today, what is still to come and when the next one is. */
export function sessionsSummary<T extends Timed>(sessions: T[], now: Date): { done: number; today: T[]; upcoming: T[]; next: T | null } {
  const live = sessions.filter((s) => s.status !== 'cancelled')
  const when = (s: T) => sessionWhen(s, now)
  const today = live.filter((s) => dayOf(new Date(s.starts_at)) === dayOf(now))
  const upcoming = live.filter((s) => when(s) === 'upcoming').sort((a, b) => a.starts_at.localeCompare(b.starts_at))
  return { done: live.filter((s) => when(s) === 'done').length, today, upcoming, next: upcoming[0] ?? null }
}
