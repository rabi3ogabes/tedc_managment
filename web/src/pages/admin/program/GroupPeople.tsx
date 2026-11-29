import clsx from 'clsx'
import { GraduationCap, Info, ShieldCheck, UserPlus, Users } from 'lucide-react'
import { useEffect, useRef, useState, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { Avatar, Badge } from '@/components/ui'
import { useGet } from '@/hooks/useApi'
import { useAuth } from '@/lib/auth'
import { fmt } from '@/lib/format'
import type { Registration } from '@/lib/types'
import type { GroupTrainer } from './GroupsTab'
import { HoursChip, useLastYearHours } from './lastYearHours'

export type GroupSupervisor = { id: string; name: string; email?: string | null; via?: 'group' | 'programme' }
export type GroupPerson = {
  id: string; name: string; title: string | null; photo_url: string | null; organization: string | null; is_external: boolean; has_account: boolean
  role: string; counts: boolean; programme: string | null; assignment: { id: string; role: string; status: string } | null; sessions: number
}
export type People = { supervisor: GroupSupervisor | null; trainers: GroupPerson[]; trainees: { current: number; waiting: number; gone: number } }
type Of = { id: string; seats_taken: number; people?: People; supervisor?: { id: string; name: string } | null; trainers?: GroupTrainer[] }

const GONE = ['cancelled', 'rejected', 'withdrawn']
const WAITING = ['pending', 'pending_manager', 'waitlisted']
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
 * they came. A trainer is proposed and a trainee is added from here as before.
 */
export default function GroupPeople({ group, manage, canAdd, onPropose, onDecide, onAdd }: {
  group: Of; manage: boolean; canAdd: boolean; onPropose: () => void; onDecide: (a: GroupTrainer) => void; onAdd: () => void
}) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const people = peopleOf(group)
  const s = people.supervisor
  const training = people.trainers.filter((x) => x.counts).length

  return (
    <div className="space-y-3">
      <div className="grid gap-3 lg:grid-cols-[minmax(0,4fr)_minmax(0,7fr)]">
        <Block icon={<ShieldCheck className="size-4" />} title={t('groups.people.supervisor')}>
          {s ? (
            <div className="flex items-center gap-3 rounded-xl bg-white p-3 ring-1 ring-navy-100">
              <Avatar name={s.name} size={40} />
              <div className="min-w-0 flex-1">
                <div className="truncate text-sm font-bold text-navy-900">{s.name}</div>
                <div className="text-[11px] leading-5 text-slate-500">{t(s.via === 'programme' ? 'groups.people.coordinator' : 'groups.people.ofGroup')}</div>
                {s.email && <div className="truncate text-[11px] leading-5 text-slate-500" dir="ltr">{s.email}</div>}
              </div>
            </div>
          ) : <p className="rounded-xl border border-dashed border-navy-100 bg-white/70 p-3 text-xs font-bold leading-6 text-navy-900">{t('groups.people.noSupervisor')}</p>}
          {(!s || s.via === 'programme') && <p className="mt-2 flex items-start gap-1.5 text-[11px] leading-5 text-slate-500"><Info className="mt-0.5 size-3.5 shrink-0" />{t(s ? 'groups.people.coordinatorHint' : 'groups.people.noSupervisorHint')}</p>}
        </Block>

        <Block icon={<GraduationCap className="size-4" />} title={t('groups.trainers.title')} count={training}
          aside={manage && <Act icon={<UserPlus className="size-3.5" />} onClick={onPropose}>{t('groups.trainers.propose')}</Act>}>
          {people.trainers.length === 0 ? (
            <div className="rounded-xl border border-dashed border-navy-100 bg-white/70 p-3"><p className="text-xs font-bold leading-6 text-navy-900">{t('groups.people.noTrainers')}</p>{manage && <p className="text-[11px] leading-5 text-slate-500">{t('groups.people.noTrainersHint')}</p>}</div>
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
                </li>
              ))}
            </ul>
          )}
        </Block>
      </div>
      <Trainees groupId={group.id} counts={people.trainees} canAdd={canAdd} onAdd={onAdd} />
    </div>
  )
}

/** The group's trainees, shown without being asked for: the first few, then the rest on request, each with the hours trained last year. */
function Trainees({ groupId, counts, canAdd, onAdd }: { groupId: string; counts: People['trainees']; canAdd: boolean; onAdd: () => void }) {
  const { t } = useTranslation()
  const [ref, seen] = useSeen<HTMLDivElement>()
  const [all, setAll] = useState(false)
  const [gone, setGone] = useState(false)
  const inGroup = counts.current + counts.waiting
  const wanted = inGroup > 0 || (gone && counts.gone > 0)
  const res = useGet<{ data: Registration[] }>(seen && wanted ? `/admin/groups/${groupId}/participants` : null, undefined, { staleTime: 0 })
  // Those who are in first, then those who wait; whoever left comes last and only when asked for.
  const order = (r: Registration) => (GONE.includes(r.status) ? 2 : WAITING.includes(r.status) ? 1 : 0)
  const listed = [...(res.data?.data ?? [])].filter((r) => gone || !GONE.includes(r.status)).sort((a, b) => order(a) - order(b))
  const rows = all ? listed : listed.slice(0, SHOWN)
  const { hours, year } = useLastYearHours(rows.map((r) => r.employee_id))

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
