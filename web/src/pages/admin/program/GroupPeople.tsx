import { useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { Check, GraduationCap, Info, Layers, Replace, ShieldCheck, Trash2, UserPlus, Users } from 'lucide-react'
import { useEffect, useRef, useState, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { Avatar, Badge } from '@/components/ui'
import { useGet } from '@/hooks/useApi'
import { api, errorMessage } from '@/lib/api'
import { useAuth } from '@/lib/auth'
import { dialogs } from '@/lib/dialogs'
import { fmt } from '@/lib/format'
import { toast } from '@/lib/toast'
import type { Registration } from '@/lib/types'
import { AddTrainerDialog, SupervisorDialog } from './GroupPeopleDialogs'
import type { GroupTrainer } from './GroupsTab'
import { HoursChip, useLastYearHours } from './lastYearHours'
import { RowButton } from './panel/parts'

export type GroupSupervisor = { id: string; name: string; email?: string | null; via?: 'group' | 'programme' }
export type GroupPerson = {
  id: string; name: string; title: string | null; photo_url: string | null; organization: string | null; is_external: boolean; has_account: boolean
  role: string; counts: boolean; programme: string | null; assignment: { id: string; role: string; status: string } | null; sessions: number
  removal?: { programme: boolean; assignment: boolean; upcoming: number; kept: number }
}
export type Planned = { status: string; supervisor: { id: string; name: string } | null; trainers: { id: string; name: string; days: number }[] }
export type People = { supervisor: GroupSupervisor | null; trainers: GroupPerson[]; trainees: { current: number; waiting: number; gone: number }; planned?: Planned | null }
type Of = { id: string; title: string; seats_taken: number; people?: People; supervisor?: { id: string; name: string } | null; trainers?: GroupTrainer[] }

const GONE = ['cancelled', 'rejected', 'withdrawn']
const WAITING = ['pending', 'pending_manager', 'waitlisted']
const APPROVABLE = ['pending', 'waitlisted']
const REMOVABLE = ['pending_manager', 'pending', 'waitlisted', 'approved']
const SHOWN = 5
const ASSIGNMENT_TONE = { approved: 'green', proposed: 'amber', rejected: 'red' } as const

/** What the page knows about a group's people. An answer without `people` (an older server) still shows the group's own assignments. */
function peopleOf(g: Of): People {
  return g.people ?? {
    supervisor: g.supervisor ? { ...g.supervisor, via: 'group' } : null,
    trainers: (g.trainers ?? []).map((x) => ({ id: x.trainer_id, name: x.name ?? '—', title: null, photo_url: null, organization: null, is_external: false, has_account: true, role: x.role, counts: x.status === 'approved', programme: null, assignment: { id: x.id, role: x.role, status: x.status }, sessions: 0 })),
    trainees: { current: g.seats_taken, waiting: 0, gone: 0 },
  }
}

/** Whether the element has come near the screen yet: a long page of groups asks for each group's trainees as it is reached. */
function useSeen<T extends Element>() {
  const ref = useRef<T>(null)
  const [seen, setSeen] = useState(() => typeof IntersectionObserver === 'undefined')
  useEffect(() => {
    const el = ref.current
    if (!el || seen) return
    const io = new IntersectionObserver((entries) => { if (entries.some((e) => e.isIntersecting)) setSeen(true) }, { rootMargin: '240px' })
    io.observe(el)
    return () => io.disconnect()
  }, [seen])
  return [ref, seen] as const
}

/** After a change to a group's people, everything that shows them reads itself again: the groups, the programme's head, the registrations, the side panel. */
function useChanged(onChanged: () => void) {
  const qc = useQueryClient()
  return () => {
    onChanged()
    void qc.invalidateQueries({ predicate: (q) => { const key = String(q.queryKey[0] ?? ''); return key !== '/admin/programs/kit-options' && (key.startsWith('/admin/programs') || key.startsWith('/admin/registrations') || key.startsWith('/admin/groups')) } })
  }
}

function Block({ icon, title, count, aside, children, className }: { icon: ReactNode; title: string; count?: number; aside?: ReactNode; children: ReactNode; className?: string }) {
  return (
    <section className={clsx('rounded-2xl bg-ivory/80 p-3.5 ring-1 ring-navy-100/70', className)}>
      <div className="mb-2.5 flex min-h-7 flex-wrap items-center justify-between gap-x-3 gap-y-1">
        <h5 className="flex items-center gap-1.5 text-xs font-extrabold text-navy-900"><span className="text-gold-600">{icon}</span>{title}{count !== undefined && <Badge color="gold">{fmt.number(count)}</Badge>}</h5>
        {aside}
      </div>
      {children}
    </section>
  )
}

function Act({ icon, children, onClick }: { icon: ReactNode; children: ReactNode; onClick: () => void }) {
  return <button type="button" onClick={onClick} className="-my-1 inline-flex min-h-9 items-center gap-1 rounded-full px-2 text-xs font-bold text-navy-800 transition hover:bg-gold-100 hover:text-navy-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gold-500">{icon}{children}</button>
}

/**
 * The people of one group on the programme page: its supervisor, its trainers and its trainees, whichever screen put
 * them there (the programme form or its side panel, the timetable, «سابر+», a nomination, an import), each with how
 * they came — and changed from here: the supervisor is chosen, changed or taken away, a trainer is added or taken out,
 * a trainee is added, approved or removed. Each action is offered to whoever holds the right it needs.
 */
export default function GroupPeople({ group, programId, several, manage, canAdd, onDecide, onAdd, onChanged }: {
  group: Of; programId: string; several: boolean; manage: boolean; canAdd: boolean; onDecide: (a: GroupTrainer) => void; onAdd: () => void; onChanged: () => void
}) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const changed = useChanged(onChanged)
  const people = peopleOf(group)
  const s = people.supervisor
  const training = people.trainers.filter((x) => x.counts).length
  const [choosing, setChoosing] = useState(false)
  const [adding, setAdding] = useState(false)
  const [busy, setBusy] = useState<string | null>(null)
  const programmes = can('programs.manage')
  const addsTrainers = programmes || manage

  const clearSupervisor = async () => {
    if (!s || !await dialogs.confirm(t('groups.people.confirmClearSupervisor', { name: s.name }))) return
    setBusy('supervisor')
    try { await api.put(`/admin/groups/${group.id}/supervisor`, { user_id: null }); toast(t('groups.people.supervisorCleared')); changed() } catch (e) { toast(errorMessage(e), 'error') } finally { setBusy(null) }
  }
  /** What taking the trainer out would undo, and whether this person holds the rights it needs. */
  const removable = (x: GroupPerson) => {
    const r = x.removal
    if (!r || !(r.programme || r.assignment || r.upcoming > 0)) return false
    return (!(r.programme || r.upcoming > 0) || programmes) && (!r.assignment || manage)
  }
  const removeTrainer = async (x: GroupPerson) => {
    const r = x.removal!
    const lines = [
      t('groups.people.confirmRemoveTrainer', { name: x.name }),
      r.programme && t(several ? 'groups.people.removeProgrammeAll' : 'groups.people.removeProgrammeOne'),
      r.assignment && t('groups.people.removeAssignment'),
      r.upcoming > 0 && t('groups.people.removeUpcoming', { n: fmt.number(r.upcoming) }),
      r.kept > 0 && t('groups.people.removeKept', { n: fmt.number(r.kept) }),
    ].filter(Boolean)
    if (!await dialogs.confirm(lines.join('\n'))) return
    setBusy(x.id)
    try { await api.delete(`/admin/groups/${group.id}/people/trainers/${x.id}`); toast(t('groups.people.trainerRemoved', { name: x.name })); changed() } catch (e) { toast(errorMessage(e), 'error') } finally { setBusy(null) }
  }

  return (
    <div className="space-y-3">
      {people.planned && (
        <div className="flex flex-wrap items-start gap-x-3 gap-y-1.5 rounded-2xl bg-amber-50 px-3.5 py-3 text-xs leading-6 text-amber-900 ring-1 ring-amber-600/20">
          <Layers className="mt-1 size-4 shrink-0" />
          <div className="min-w-0 flex-[1_1_16rem]">
            <p className="font-extrabold">{t(people.planned.status === 'submitted' ? 'groups.people.planned.submitted' : 'groups.people.planned.draft')}</p>
            <p>
              {[people.planned.supervisor && t('groups.people.planned.supervisor', { name: people.planned.supervisor.name }),
                ...people.planned.trainers.map((x) => t('groups.people.planned.trainer', { name: x.name, n: fmt.number(x.days) }))].filter(Boolean).join(' · ')}
            </p>
            <p className="text-amber-800/90">{t('groups.people.planned.hint')}</p>
          </div>
          {can('saber.view') && <Link to="/admin/saber" className="inline-flex min-h-9 items-center rounded-full px-2 font-bold underline underline-offset-4 hover:bg-amber-100">{t('groups.people.planned.open')}</Link>}
        </div>
      )}

      <div className="grid gap-3 lg:grid-cols-[minmax(0,4fr)_minmax(0,7fr)]">
        <Block icon={<ShieldCheck className="size-4" />} title={t('groups.people.supervisor')}
          aside={manage && <Act icon={s?.via === 'group' ? <Replace className="size-3.5" /> : <UserPlus className="size-3.5" />} onClick={() => setChoosing(true)}>{t(s?.via === 'group' ? 'groups.people.change' : 'groups.people.assign')}</Act>}>
          {s ? (
            <div className="flex items-center gap-3 rounded-xl bg-white p-3 ring-1 ring-navy-100">
              <Avatar name={s.name} size={40} />
              <div className="min-w-0 flex-1">
                <div className="truncate text-sm font-bold text-navy-900">{s.name}</div>
                <div className="text-[11px] leading-5 text-slate-500">{t(s.via === 'programme' ? 'groups.people.coordinator' : 'groups.people.ofGroup')}</div>
                {s.email && <div className="truncate text-[11px] leading-5 text-slate-500" dir="ltr">{s.email}</div>}
              </div>
              {manage && s.via === 'group' && <RowButton danger label={t('groups.people.clearSupervisor', { name: s.name })} busy={busy === 'supervisor'} onClick={() => void clearSupervisor()}><Trash2 className="size-4" /></RowButton>}
            </div>
          ) : <p className="rounded-xl border border-dashed border-navy-100 bg-white/70 p-3 text-xs font-bold leading-6 text-navy-900">{t('groups.people.noSupervisor')}</p>}
          {(!s || s.via === 'programme') && <p className="mt-2 flex items-start gap-1.5 text-[11px] leading-5 text-slate-500"><Info className="mt-0.5 size-3.5 shrink-0" />{t(s ? 'groups.people.coordinatorHint' : manage ? 'groups.people.noSupervisorDo' : 'groups.people.noSupervisorHint')}</p>}
        </Block>

        <Block icon={<GraduationCap className="size-4" />} title={t('groups.trainers.title')} count={training}
          aside={addsTrainers && <Act icon={<UserPlus className="size-3.5" />} onClick={() => setAdding(true)}>{t('groups.people.addTrainer')}</Act>}>
          {people.trainers.length === 0 ? (
            <div className="rounded-xl border border-dashed border-navy-100 bg-white/70 p-3"><p className="text-xs font-bold leading-6 text-navy-900">{t('groups.people.noTrainers')}</p>{addsTrainers && <p className="text-[11px] leading-5 text-slate-500">{t('groups.people.noTrainersHint')}</p>}</div>
          ) : (
            <ul className="divide-y divide-navy-50 overflow-hidden rounded-xl bg-white ring-1 ring-navy-100">
              {people.trainers.map((x) => (
                <li key={x.id} className="flex items-start gap-3 p-3">
                  <Avatar name={x.name} src={x.photo_url} size={36} />
                  <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-baseline gap-x-2">
                      <span className={clsx('text-sm font-bold', x.counts ? 'text-navy-900' : 'text-slate-600')}>{x.name}</span>
                      <span className="text-[11px] text-slate-500">{t(`groups.trainers.${x.role === 'assistant' ? 'assistant' : 'lead'}`)}</span>
                    </div>
                    {(x.title || x.organization) && <div className="truncate text-[11px] leading-5 text-slate-500">{[x.title, x.organization].filter(Boolean).join(' · ')}</div>}
                    <div className="mt-1.5 flex flex-wrap items-center gap-1.5">
                      {x.programme && <span title={t('groups.people.ofProgrammeHint')}><Badge color="gold" className="font-normal">{t('groups.people.ofProgramme')}</Badge></span>}
                      {x.assignment && <Badge color={ASSIGNMENT_TONE[x.assignment.status as keyof typeof ASSIGNMENT_TONE] ?? 'gray'} className="font-normal">{t(`groups.people.assignment.${x.assignment.status}`, { defaultValue: x.assignment.status })}</Badge>}
                      {x.sessions > 0 && <span title={t('groups.people.sessionsHint')}><Badge color="navy" className="font-normal">{t('groups.people.sessions', { n: fmt.number(x.sessions) })}</Badge></span>}
                      {x.is_external && <Badge color="blue" className="font-normal">{t('groups.people.external')}</Badge>}
                      {!x.has_account && <span title={t('groups.people.noAccountHint')}><Badge color="amber" className="font-normal">{t('groups.people.noAccount')}</Badge></span>}
                      {x.assignment?.status === 'proposed' && can('trainers.approve') && (
                        <button type="button" onClick={() => onDecide({ id: x.assignment!.id, trainer_id: x.id, name: x.name, role: x.assignment!.role, status: x.assignment!.status })} className="text-xs font-bold text-navy-800 underline underline-offset-4 hover:text-gold-700">{t('groups.people.decide')}</button>
                      )}
                    </div>
                  </div>
                  {removable(x) && <RowButton danger label={t('groups.people.removeTrainer', { name: x.name })} busy={busy === x.id} disabled={busy !== null} onClick={() => void removeTrainer(x)}><Trash2 className="size-4" /></RowButton>}
                </li>
              ))}
            </ul>
          )}
        </Block>
      </div>
      <Trainees groupId={group.id} counts={people.trainees} canAdd={canAdd} onAdd={onAdd} onChanged={changed} />

      <SupervisorDialog group={choosing ? group : null} onClose={() => setChoosing(false)} onDone={changed} />
      <AddTrainerDialog group={adding ? group : null} programId={programId} several={several} inGroup={people.trainers.filter((x) => x.counts || x.assignment?.status === 'proposed').map((x) => x.id)} onClose={() => setAdding(false)} onDone={changed} />
    </div>
  )
}

/** The group's trainees, shown without being asked for: the first few, then the rest on request, each with the hours trained last year — approved or removed from the row. */
function Trainees({ groupId, counts, canAdd, onAdd, onChanged }: { groupId: string; counts: People['trainees']; canAdd: boolean; onAdd: () => void; onChanged: () => void }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const edits = can('registrations.manage')
  const [ref, seen] = useSeen<HTMLDivElement>()
  const [all, setAll] = useState(false)
  const [gone, setGone] = useState(false)
  const [busy, setBusy] = useState<string | null>(null)
  const inGroup = counts.current + counts.waiting
  const wanted = inGroup > 0 || (gone && counts.gone > 0)
  const res = useGet<{ data: Registration[] }>(seen && wanted ? `/admin/groups/${groupId}/participants` : null, undefined, { staleTime: 0 })
  // Those who are in first, then those who wait; whoever left comes last and only when asked for.
  const order = (r: Registration) => (GONE.includes(r.status) ? 2 : WAITING.includes(r.status) ? 1 : 0)
  const listed = [...(res.data?.data ?? [])].filter((r) => gone || !GONE.includes(r.status)).sort((a, b) => order(a) - order(b))
  const rows = all ? listed : listed.slice(0, SHOWN)
  const { hours, year } = useLastYearHours(rows.map((r) => r.employee_id))
  const name = (r: Registration) => r.employee?.name ?? r.employee?.employee_no ?? ''

  const move = async (r: Registration, status: 'approved' | 'cancelled') => {
    if (status === 'cancelled' && !await dialogs.confirm(t('groups.people.confirmRemoveTrainee', { name: name(r) }))) return
    setBusy(r.id)
    try {
      await api.patch(`/admin/registrations/${r.id}/status`, { status })
      toast(t(status === 'approved' ? 'groups.people.traineeApproved' : 'groups.people.traineeRemoved', { name: name(r) })); onChanged()
    } catch (e) { toast(errorMessage(e), 'error') } finally { setBusy(null) }
  }

  return (
    <div ref={ref}>
      <Block icon={<Users className="size-4" />} title={t('groups.trainees.title')} count={counts.current}
        aside={<span className="flex flex-wrap items-center gap-x-2 gap-y-1">
          {counts.waiting > 0 && <Badge color="amber" className="font-normal">{t('groups.people.waiting', { n: fmt.number(counts.waiting) })}</Badge>}
          {canAdd && <Act icon={<UserPlus className="size-3.5" />} onClick={onAdd}>{t('groups.trainees.add')}</Act>}
        </span>}>
        {!wanted ? <p className="rounded-xl border border-dashed border-navy-100 bg-white/70 p-3 text-xs font-bold leading-6 text-navy-900">{t('groups.trainees.none')}</p>
          : res.isError ? <p className="rounded-xl bg-white p-3 text-xs text-danger ring-1 ring-navy-100">{t('groups.people.failed')} <button type="button" onClick={() => void res.refetch()} className="font-bold underline underline-offset-4">{t('groups.people.retry')}</button></p>
            : !res.data ? <ul className="divide-y divide-navy-50 overflow-hidden rounded-xl bg-white ring-1 ring-navy-100" role="status" aria-label={t('groups.people.loading')}>{Array.from({ length: Math.min(SHOWN, Math.max(1, inGroup)) }, (_, i) => <li key={i} className="flex items-center gap-3 p-3"><span className="size-9 animate-pulse rounded-full bg-navy-50" /><span className="h-3 w-40 animate-pulse rounded bg-navy-50" /></li>)}</ul>
              : (
                <>
                  <ul className={clsx('divide-y divide-navy-50 overflow-hidden rounded-xl bg-white ring-1 ring-navy-100', all && listed.length > 8 && 'max-h-96 overflow-y-auto')}>
                    {rows.map((r) => (
                      <li key={r.id} className={clsx('flex flex-wrap items-center gap-x-3 gap-y-1.5 p-3', GONE.includes(r.status) && 'opacity-60')}>
                        <Avatar name={r.employee?.name ?? '—'} size={36} />
                        <span className="min-w-0 flex-[1_1_calc(100%-3.5rem)] sm:flex-1">
                          <span className="block truncate text-sm font-bold text-navy-900">{r.employee?.name}</span>
                          <span className="block truncate text-[11px] leading-5 text-slate-500"><span className="font-mono" dir="ltr">{r.employee?.employee_no}</span>{r.employee?.school?.name ? ` · ${r.employee.school.name}` : ''}{r.employee?.job_title ? ` · ${r.employee.job_title.name}` : ''}</span>
                        </span>
                        <span className="ms-12 flex flex-wrap items-center gap-2 sm:ms-0">
                          <HoursChip hours={hours[r.employee_id]} year={year} />
                          <Badge color={r.status === 'approved' || r.status === 'completed' ? 'green' : r.status === 'waitlisted' ? 'blue' : GONE.includes(r.status) ? 'gray' : 'amber'}>{t(`status.${r.status}`)}</Badge>
                          {edits && (APPROVABLE.includes(r.status) || REMOVABLE.includes(r.status)) && (
                            <span className="flex items-center">
                              {APPROVABLE.includes(r.status) && <RowButton label={t('groups.people.approveTrainee', { name: name(r) })} busy={busy === r.id} disabled={busy !== null} onClick={() => void move(r, 'approved')} className="hover:!bg-emerald-50 hover:!text-emerald-700"><Check className="size-4" /></RowButton>}
                              {REMOVABLE.includes(r.status) && <RowButton danger label={t('groups.people.removeTrainee', { name: name(r) })} busy={busy === r.id} disabled={busy !== null} onClick={() => void move(r, 'cancelled')}><Trash2 className="size-4" /></RowButton>}
                            </span>
                          )}
                        </span>
                      </li>
                    ))}
                  </ul>
                  {listed.length > SHOWN && <button type="button" onClick={() => setAll((v) => !v)} aria-expanded={all} className="mt-2 inline-flex min-h-9 items-center rounded-full px-2 text-xs font-bold text-navy-800 hover:bg-gold-100">{all ? t('groups.people.showLess') : t('groups.people.showAll', { n: fmt.number(listed.length) })}</button>}
                </>
              )}
        {counts.gone > 0 && <p className="mt-2 text-[11px] leading-5 text-slate-500">{t('groups.people.gone', { n: fmt.number(counts.gone) })} <button type="button" onClick={() => setGone((v) => !v)} aria-pressed={gone} className="font-bold text-navy-800 underline underline-offset-4">{t(gone ? 'groups.people.hideGone' : 'groups.people.showGone')}</button></p>}
      </Block>
    </div>
  )
}
