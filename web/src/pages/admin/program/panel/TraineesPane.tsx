import { keepPreviousData } from '@tanstack/react-query'
import clsx from 'clsx'
import { Check, Info, Pencil, Plus, Trash2, UserPlus, UserRoundSearch, Users } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { Avatar, Badge, Button, StatusBadge } from '@/components/ui'
import { useGet } from '@/hooks/useApi'
import { api, errorMessage } from '@/lib/api'
import { dialogs } from '@/lib/dialogs'
import { fmt } from '@/lib/format'
import { toast } from '@/lib/toast'
import type { Paginated, Registration } from '@/lib/types'
import { useDebounced } from '../../notifications/shared'
import type { Candidate, Panel } from './panelData'
import { Nothing, PaneHeading, RowButton, Rows, SearchBox } from './parts'

type Show = 'current' | 'waiting' | 'gone'
const SHOWN: Record<Show, string> = { current: 'pending_manager,pending,approved,waitlisted,completed', waiting: 'pending_manager,pending,waitlisted', gone: 'cancelled,rejected,withdrawn' }
/** What a registration can become from here (the server holds the full table; a refusal is shown as it answers). */
const NEXT: Record<string, string[]> = { pending_manager: ['rejected'], pending: ['approved', 'waitlisted', 'rejected'], waitlisted: ['approved', 'rejected'], approved: [] }
const REMOVABLE = ['pending_manager', 'pending', 'waitlisted', 'approved']
const PAGE = 25

/** The trainees of the programme: found by name or number and added to a group, then edited or removed from the list below. */
export default function TraineesPane({ panel, refresh, touch }: { panel: Panel; refresh: () => void; touch: () => void }) {
  const { t } = useTranslation()
  const pid = panel.program.id
  const groups = panel.groups.filter((g) => g.open)
  const [groupId, setGroupId] = useState(() => (groups.find((g) => g.seats_available > 0) ?? groups[0])?.id ?? '')
  const group = groups.find((g) => g.id === groupId) ?? groups[0]

  // ── finding somebody to add
  const [q, setQ] = useState('')
  const term = useDebounced(q.trim(), 300)
  const searching = panel.can.add_trainees && !!group && term.length >= 2
  const found = useGet<{ data: Candidate[]; meta: { more: boolean } }>(searching ? `/admin/groups/${group.id}/trainee-search` : null, { q: term }, { staleTime: 0, retry: false, placeholderData: keepPreviousData })
  const [busy, setBusy] = useState<string | null>(null)
  const [exception, setException] = useState<{ id: string; why: string } | null>(null)
  const [fresh, setFresh] = useState<string[]>([])
  const candidates = searching ? found.data?.data ?? [] : []
  const addable = candidates.filter((c) => c.can_add)

  const done = (ids: string[]) => { setFresh((f) => [...f, ...ids]); refresh(); touch() }
  const add = async (list: Candidate[]) => {
    if (!group || !list.length) return
    setBusy(list.length > 1 ? 'all' : list[0].id)
    try {
      const { data } = await api.post(`/admin/groups/${group.id}/trainees`, { employee_ids: list.map((c) => c.id) })
      const results = data.data as { employee_id: string; ok: boolean; message?: string }[]
      const ok = results.filter((r) => r.ok)
      const failed = results.filter((r) => !r.ok)
      if (ok.length === 1) toast(t('pp.trainees.added', { name: list.find((c) => c.id === ok[0].employee_id)?.name ?? '', group: group.title }))
      else if (ok.length > 1) toast(t('pp.trainees.addedMany', { n: fmt.number(ok.length) }))
      if (failed.length) toast(list.length === 1 ? failed[0].message ?? '' : t('pp.trainees.someFailed', { n: fmt.number(failed.length), why: [...new Set(failed.map((f) => f.message))].join(' · ') }), 'error')
      done(ok.map((r) => r.employee_id))
    } catch (e) { toast(errorMessage(e), 'error') } finally { setBusy(null) }
  }
  const addException = async (c: Candidate) => {
    if (!group || !exception || exception.why.trim().length < 3) return
    setBusy(c.id)
    try {
      const { data } = await api.post(`/admin/programs/${pid}/nominations`, { employee_ids: [c.id], override: true, justification: exception.why.trim(), group_id: group.id })
      const result = (data.data as { ok: boolean; message?: string }[])[0]
      if (result?.ok) { toast(t('pp.trainees.added', { name: c.name ?? '', group: group.title })); setException(null); done([c.id]) } else toast(result?.message ?? '', 'error')
    } catch (e) { toast(errorMessage(e), 'error') } finally { setBusy(null) }
  }

  // ── the registered
  const [show, setShow] = useState<Show>('current')
  const [filter, setFilter] = useState('')
  const filterTerm = useDebounced(filter.trim(), 300)
  const [pages, setPages] = useState(1)
  const list = useGet<Paginated<Registration>>(panel.can.view_trainees ? '/admin/registrations' : null, { program_id: pid, status: SHOWN[show], q: filterTerm || undefined, per_page: Math.min(100, PAGE * pages) }, { staleTime: 0, placeholderData: keepPreviousData })
  const rows = list.data?.data ?? []
  const total = list.data?.meta?.total ?? rows.length
  const [editing, setEditing] = useState<{ id: string; status: string; group: string } | null>(null)
  const [saving, setSaving] = useState<string | null>(null)
  const name = (r: Registration) => r.employee?.name ?? r.employee?.employee_no ?? ''

  const save = async (r: Registration) => {
    if (!editing) return
    setSaving(r.id)
    try {
      if (editing.status) await api.patch(`/admin/registrations/${r.id}/status`, { status: editing.status })
      if (editing.group && editing.group !== r.group?.id) {
        const { data } = await api.post('/admin/registrations/assign-group', { registration_ids: [r.id], group_id: editing.group })
        const result = (data.data as { ok: boolean; message?: string }[])[0]
        // The group may refuse (no seat left, a clash of times): its own words are shown, and the row stays open to choose again.
        if (!result?.ok) { toast(result?.message ?? '', 'error'); return }
      }
      toast(t('pp.trainees.saved')); setEditing(null)
    } catch (e) { toast(errorMessage(e), 'error') } finally { setSaving(null); refresh(); touch() }
  }
  const remove = async (r: Registration) => {
    if (!await dialogs.confirm(t('pp.trainees.confirmRemove', { name: name(r) }))) return
    setSaving(r.id)
    try { await api.patch(`/admin/registrations/${r.id}/status`, { status: 'cancelled' }); toast(t('pp.trainees.removed', { name: name(r) })) } catch (e) { toast(errorMessage(e), 'error') } finally { setSaving(null); refresh(); touch() }
  }

  return (
    <div className="space-y-6">
      {panel.can.add_trainees && (
        <section>
          <PaneHeading>{t('pp.trainees.find')}</PaneHeading>
          {!group ? (
            <div className="rounded-2xl bg-amber-50 px-4 py-3.5 text-xs leading-6 text-amber-900 ring-1 ring-amber-600/20">
              <p className="font-extrabold">{t(panel.groups.length ? 'pp.trainees.noGroupTitle' : 'pp.trainees.noGroupNone')}</p>
              {panel.groups.length > 0 && (
                <ul className="mt-1.5 space-y-1">
                  {panel.groups.map((g) => <li key={g.id} className="flex flex-wrap items-center gap-2"><span className="font-semibold">{g.title}</span><Badge color={g.status === 'cancelled' ? 'red' : 'gray'} className="font-normal">{t(`groups.status.${g.status}`, { defaultValue: g.status })}</Badge></li>)}
                </ul>
              )}
              <p className="mt-1.5">{t('pp.trainees.noGroupDo')}</p>
              {panel.can.open_program && <Link to={`/admin/programs/${pid}?tab=groups`} className="mt-2 inline-flex min-h-10 items-center gap-1.5 rounded-full bg-navy-900 px-4 text-xs font-bold text-white transition hover:bg-navy-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gold-500"><Plus className="size-4" />{t('pp.trainees.noGroupOpen')}</Link>}
            </div>
          ) : (
            <div className="space-y-2.5">
              <SearchBox value={q} onChange={setQ} placeholder={t('pp.trainees.placeholder')} clearLabel={t('pp.trainees.cancel')} busy={searching && found.isFetching} autoFocus={window.matchMedia('(pointer: fine)').matches} />
              {groups.length > 1 && (
                <label className="flex items-center gap-2 text-xs text-slate-600">
                  <span className="shrink-0 font-bold">{t('pp.trainees.group')}</span>
                  <select className="input h-10 py-0 text-xs" value={group.id} onChange={(e) => setGroupId(e.target.value)}>
                    {groups.map((g) => <option key={g.id} value={g.id}>{g.seats_available > 0 ? t('pp.trainees.groupSeats', { title: g.title, n: fmt.number(g.seats_available) }) : t('pp.trainees.groupFull', { title: g.title })}</option>)}
                  </select>
                </label>
              )}
              {!searching ? <p className="px-1 text-xs leading-6 text-slate-500">{t('pp.trainees.hint')}</p>
                : found.isLoading ? <p className="px-1 text-xs text-slate-500" role="status">{t('pp.trainees.searching')}</p>
                : candidates.length === 0 ? <Nothing icon={<UserRoundSearch className="size-5" />} title={t('pp.trainees.none')} hint={t('pp.trainees.noneHint')} />
                : (
                  <>
                    <Rows>
                      {candidates.map((c) => (
                        <li key={c.id} className="p-3">
                          <div className="flex items-start gap-3">
                            <Avatar name={c.name ?? c.employee_no} size={38} />
                            <div className="min-w-0 flex-1">
                              <div className="truncate text-sm font-bold text-navy-900">{c.name ?? c.employee_no}</div>
                              <div className="mt-0.5 flex flex-wrap gap-x-2 text-[11px] leading-5 text-slate-500">
                                <span className="font-mono" dir="ltr">{c.employee_no}</span>{c.job_title && <span>{c.job_title}</span>}{c.school && <span>{c.school}</span>}
                                {c.hours_last_year > 0 && <span>{t('pp.trainees.lastYear', { n: fmt.number(c.hours_last_year) })}</span>}
                              </div>
                              {!c.can_add && <p className={clsx('mt-1.5 flex items-start gap-1.5 text-xs leading-5', c.reason === 'already_in_group' ? 'text-emerald-700' : 'text-amber-800')}>
                                {c.reason === 'already_in_group' ? <Check className="mt-0.5 size-3.5 shrink-0" /> : <Info className="mt-0.5 size-3.5 shrink-0" />}<span>{c.message}</span>
                              </p>}
                            </div>
                            {c.can_add ? <Button size="sm" variant="gold" icon={<UserPlus className="size-4" />} loading={busy === c.id} disabled={busy !== null} onClick={() => void add([c])}>{t('pp.trainees.add')}</Button>
                              : c.can_override && panel.can.override_audience && exception?.id !== c.id && <Button size="sm" variant="outline" disabled={busy !== null} onClick={() => setException({ id: c.id, why: '' })}>{t('pp.trainees.exception')}</Button>}
                          </div>
                          {exception?.id === c.id && (
                            <div className="mt-3 rounded-xl bg-ivory p-3">
                              <label className="block text-xs font-bold text-navy-900">{t('pp.trainees.exceptionWhy')}
                                <textarea className="input mt-1.5 min-h-16 text-sm font-normal" value={exception.why} onChange={(e) => setException({ id: c.id, why: e.target.value })} maxLength={1000} />
                              </label>
                              <p className="mt-1 text-[11px] text-slate-500">{t('pp.trainees.exceptionHint')}</p>
                              <div className="mt-2 flex gap-2">
                                <Button size="sm" variant="gold" loading={busy === c.id} disabled={exception.why.trim().length < 3} onClick={() => void addException(c)}>{t('pp.trainees.exceptionGo')}</Button>
                                <Button size="sm" variant="ghost" onClick={() => setException(null)}>{t('pp.trainees.cancel')}</Button>
                              </div>
                            </div>
                          )}
                        </li>
                      ))}
                    </Rows>
                    <div className="flex flex-wrap items-center justify-between gap-2 px-1">
                      <span className="text-[11px] text-slate-500">{found.data?.meta.more ? t('pp.trainees.more') : ''}</span>
                      {addable.length > 1 && <Button size="sm" variant="primary" loading={busy === 'all'} disabled={busy !== null} onClick={() => void add(addable)}>{t('pp.trainees.addAll', { n: fmt.number(addable.length) })}</Button>}
                    </div>
                  </>
                )}
            </div>
          )}
        </section>
      )}

      <section>
        <PaneHeading aside={panel.can.view_trainees && <span className="text-xs tabular-nums text-slate-500">{t('pp.trainees.count', { n: fmt.number(total) })}</span>}>{t('pp.trainees.list')}</PaneHeading>
        {!panel.can.view_trainees ? <p className="rounded-2xl bg-white px-4 py-3 text-xs text-slate-600 ring-1 ring-navy-100">{t('pp.trainees.noView')}</p> : (
          <div className="space-y-2.5">
            <div className="flex flex-wrap gap-1.5" role="group" aria-label={t('pp.trainees.show.label')}>
              {(['current', 'waiting', 'gone'] as Show[]).map((s) => (
                <button key={s} type="button" aria-pressed={show === s} onClick={() => { setShow(s); setPages(1); setEditing(null) }}
                  className={clsx('min-h-9 rounded-full px-3.5 text-xs font-bold transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gold-500', show === s ? 'bg-navy-900 text-white' : 'bg-white text-slate-600 ring-1 ring-navy-100 hover:text-navy-900')}>
                  {t(`pp.trainees.show.${s}`)}{s === 'waiting' && panel.counts.waiting > 0 && <span className="ms-1.5 tabular-nums opacity-80">{fmt.number(panel.counts.waiting)}</span>}
                </button>
              ))}
            </div>
            {(total > 6 || filter) && <SearchBox value={filter} onChange={(v) => { setFilter(v); setPages(1) }} placeholder={t('pp.trainees.filter')} clearLabel={t('pp.trainees.cancel')} busy={list.isFetching && !!filterTerm} />}
            {list.isLoading ? <p className="px-1 text-xs text-slate-500" role="status">{t('pp.trainees.searching')}</p>
              : rows.length === 0 ? (filterTerm || show !== 'current' ? <p className="rounded-2xl bg-white px-4 py-5 text-center text-xs text-slate-500 ring-1 ring-navy-100">{t('pp.trainees.emptyFilter')}</p>
                : <Nothing icon={<Users className="size-5" />} title={t('pp.trainees.empty')} hint={panel.can.add_trainees ? t('pp.trainees.emptyHint') : undefined} />)
              : (
                <Rows>
                  {rows.map((r) => {
                    const next = panel.can.manage_trainees ? NEXT[r.status] ?? [] : []
                    const movable = panel.can.manage_trainees && groups.length > 1 && REMOVABLE.includes(r.status)
                    const open = editing?.id === r.id
                    return (
                      <li key={r.id} className={clsx('p-3', fresh.includes(r.employee_id) && 'sheet-row-new')}>
                        <div className="flex items-center gap-3">
                          <Avatar name={name(r)} size={38} />
                          <div className="min-w-0 flex-1">
                            <div className="truncate text-sm font-bold text-navy-900">{name(r)}</div>
                            <div className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px] leading-5 text-slate-500">
                              <span className="font-mono" dir="ltr">{r.employee?.employee_no}</span>{r.employee?.school?.name && <span className="truncate">{r.employee.school.name}</span>}
                            </div>
                            <div className="mt-1.5 flex flex-wrap items-center gap-1.5"><StatusBadge status={r.status} />{panel.groups.length > 1 && r.group && <Badge color="gray" className="font-normal">{r.group.title}</Badge>}</div>
                          </div>
                          {(next.length > 0 || movable) && <RowButton label={t('pp.trainees.edit', { name: name(r) })} aria-expanded={open} onClick={() => setEditing(open ? null : { id: r.id, status: '', group: r.group?.id ?? '' })} className={open ? 'bg-navy-100/70 text-navy-900' : undefined}><Pencil className="size-4" /></RowButton>}
                          {panel.can.manage_trainees && REMOVABLE.includes(r.status) && <RowButton danger label={t('pp.trainees.remove', { name: name(r) })} busy={saving === r.id && !open} onClick={() => void remove(r)}><Trash2 className="size-4" /></RowButton>}
                        </div>
                        {open && editing && (
                          <div className="mt-3 grid gap-2.5 rounded-xl bg-ivory p-3 sm:grid-cols-2">
                            {next.length > 0 && (
                              <label className="block text-xs font-bold text-navy-900">{t('pp.trainees.status')}
                                <select className="input mt-1.5 h-10 py-0 text-sm font-normal" value={editing.status} onChange={(e) => setEditing({ ...editing, status: e.target.value })}>
                                  <option value="">{t('pp.trainees.keep')}</option>
                                  {next.map((s) => <option key={s} value={s}>{t(`pp.trainees.to.${s}`)}</option>)}
                                </select>
                              </label>
                            )}
                            {movable && (
                              <label className="block text-xs font-bold text-navy-900">{t('pp.trainees.toGroup')}
                                <select className="input mt-1.5 h-10 py-0 text-sm font-normal" value={editing.group} onChange={(e) => setEditing({ ...editing, group: e.target.value })}>
                                  {!groups.some((g) => g.id === r.group?.id) && <option value={r.group?.id ?? ''}>{r.group?.title ?? '—'}</option>}
                                  {groups.map((g) => <option key={g.id} value={g.id}>{g.id === r.group?.id ? g.title : g.seats_available > 0 ? t('pp.trainees.groupSeats', { title: g.title, n: fmt.number(g.seats_available) }) : t('pp.trainees.groupFull', { title: g.title })}</option>)}
                                </select>
                              </label>
                            )}
                            <div className="flex gap-2 sm:col-span-2">
                              <Button size="sm" variant="gold" loading={saving === r.id} disabled={!editing.status && (!editing.group || editing.group === (r.group?.id ?? ''))} onClick={() => void save(r)}>{t('pp.trainees.save')}</Button>
                              <Button size="sm" variant="ghost" onClick={() => setEditing(null)}>{t('pp.trainees.cancel')}</Button>
                            </div>
                          </div>
                        )}
                      </li>
                    )
                  })}
                </Rows>
              )}
            {rows.length < total && rows.length < 100 && <div className="text-center"><Button size="sm" variant="outline" loading={list.isFetching} onClick={() => setPages((n) => n + 1)}>{t('pp.trainees.showMore')}</Button></div>}
          </div>
        )}
      </section>
    </div>
  )
}
