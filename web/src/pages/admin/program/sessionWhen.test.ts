import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { daysAway, sessionsSummary, sessionWhen } from './sessionWhen.ts'

// Local times throughout: a session is «today» by the clock of whoever reads the list.
const at = (day: number, hour: number) => new Date(2026, 11, day, hour, 0, 0).toISOString()
const session = (day: number, from: number, to: number, status = 'scheduled') => ({ starts_at: at(day, from), ends_at: at(day, to), status })
const NOW = new Date(2026, 11, 2, 9, 30, 0)

describe('where a session stands against the clock', () => {
  it('tells a held session, the one running, one later today and one still to come', () => {
    assert.equal(sessionWhen(session(1, 8, 11), NOW), 'done')
    assert.equal(sessionWhen(session(2, 7, 9), NOW), 'done')
    assert.equal(sessionWhen(session(2, 8, 11), NOW), 'now')
    assert.equal(sessionWhen(session(2, 13, 15), NOW), 'today')
    assert.equal(sessionWhen(session(3, 8, 11), NOW), 'upcoming')
  })

  it('keeps a session marked completed as held, and a cancelled one apart', () => {
    assert.equal(sessionWhen(session(3, 8, 11, 'completed'), NOW), 'done')
    assert.equal(sessionWhen(session(2, 8, 11, 'cancelled'), NOW), 'cancelled')
  })

  it('counts the days to a session by the calendar, not by hours', () => {
    assert.equal(daysAway(at(2, 23), NOW), 0)
    assert.equal(daysAway(at(3, 0), NOW), 1)
    assert.equal(daysAway(at(4, 8), NOW), 2)
    assert.equal(daysAway(at(1, 8), NOW), -1)
  })

  it('sums the list up: held, today, to come, and the next one', () => {
    const list = [session(1, 8, 11), session(2, 8, 11), session(2, 13, 15), session(5, 8, 11), session(3, 8, 11), session(4, 8, 11, 'cancelled')]
    const sum = sessionsSummary(list, NOW)
    assert.equal(sum.done, 1)
    assert.equal(sum.today.length, 2)
    assert.equal(sum.upcoming.length, 2)
    assert.equal(sum.next, list[4])
  })
})
