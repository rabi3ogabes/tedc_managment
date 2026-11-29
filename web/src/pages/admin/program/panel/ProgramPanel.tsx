import { ArrowUpLeft, CalendarDays, Clock, GraduationCap, Library, RotateCw, Users, X } from 'lucide-react'
import { useId, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { StatusBadge } from '@/components/ui'
import { Drawer } from '@/components/ui/Drawer'
import { Segmented } from '@/components/ui/Segmented'
import { Skeleton } from '@/components/ui/Skeleton'
import { fmt } from '@/lib/format'
import KitsPane from './KitsPane'
import { usePanel } from './panelData'
import TraineesPane from './TraineesPane'
import TrainersPane from './TrainersPane'

type Section = 'trainees' | 'trainers' | 'kits'

/**
 * The programme's side panel. Pressing a programme in the list opens it from the side: who is registered, who trains
 * it and which kits it teaches from, each added to, changed and removed here, with the list still there underneath.
 * `page` is left out when the panel is opened from the programme page itself.
 */
export default function ProgramPanel({ programId, onClose, page = true }: { programId: string | null; onClose: () => void; page?: boolean }) {
  const { t } = useTranslation()
  const titleId = useId()
  const [section, setSection] = useState<Section>('trainees')
  const { panel, loading, failed, refetch, put, touch } = usePanel(programId)
  const p = panel?.program
  const taken = p ? Math.min(100, p.capacity > 0 ? (p.seats_taken / p.capacity) * 100 : 0) : 0
  const count = (n: number | undefined) => n === undefined ? null : <span className="rounded-full bg-current/10 px-1.5 text-[11px] font-bold tabular-nums">{fmt.number(n)}</span>
  const readOnly = !!panel && !panel.can.add_trainees && !panel.can.manage_trainees && !panel.can.manage_trainers && !panel.can.manage_kits

  return (
    <Drawer open={!!programId} onClose={onClose} labelledBy={titleId}>
      <header className="relative shrink-0 bg-navy-900 px-5 pb-5 pt-4 text-white sm:px-6">
        <div className="flex items-center gap-2">
          {p ? <span className="rounded-lg bg-white/10 px-2 py-1 font-mono text-[11px] font-bold text-gold-300" dir="ltr">{p.code}</span> : <Skeleton className="h-6 w-24 opacity-20" />}
          {p && <StatusBadge status={p.status} />}
          <button type="button" onClick={onClose} aria-label={t('pp.close')} className="ms-auto grid size-10 place-items-center rounded-full text-white/80 transition hover:bg-white/10 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gold-300"><X className="size-5" /></button>
        </div>
        <h2 id={titleId} className="mt-3 line-clamp-2 text-xl font-extrabold leading-8">{p?.title ?? t('pp.title')}</h2>
        {p && (
          <>
            <div className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-white/75">
              <span className="inline-flex items-center gap-1.5"><CalendarDays className="size-3.5 text-gold-300" />{fmt.date(p.start_date, { day: 'numeric', month: 'short' })} – {fmt.date(p.end_date, { day: 'numeric', month: 'short', year: 'numeric' })}</span>
              <span className="inline-flex items-center gap-1.5"><Clock className="size-3.5 text-gold-300" />{t('pp.hours', { n: fmt.number(p.total_hours) })}</span>
              <span>{t(`modes.${p.delivery_mode}`)}</span>
            </div>
            <div className="mt-4 flex items-center gap-3">
              <div className="h-1.5 flex-1 overflow-hidden rounded-full bg-white/15" role="img" aria-label={t('pp.seats', { taken: fmt.number(p.seats_taken), capacity: fmt.number(p.capacity) })}>
                <div className="h-full rounded-full bg-gold-300 transition-[width] duration-500 ease-out motion-reduce:transition-none" style={{ width: `${taken}%` }} />
              </div>
              <span className="text-xs font-bold tabular-nums text-white/90">{t('pp.seats', { taken: fmt.number(p.seats_taken), capacity: fmt.number(p.capacity) })}</span>
            </div>
            {page && panel.can.open_program && (
              <Link to={`/admin/programs/${p.id}`} className="mt-3 inline-flex min-h-9 items-center gap-1.5 text-xs font-bold text-gold-200 underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gold-300">
                {t('pp.page')}<ArrowUpLeft className="size-3.5 ltr:-scale-x-100" />
              </Link>
            )}
          </>
        )}
      </header>

      {failed ? (
        <div className="m-5 rounded-2xl border border-navy-100 bg-white p-6 text-center">
          <p className="text-sm font-bold text-navy-900">{t('pp.failed')}</p>
          <button type="button" onClick={() => void refetch()} className="mt-3 inline-flex min-h-10 items-center gap-2 rounded-xl bg-navy-900 px-4 text-sm font-bold text-white"><RotateCw className="size-4" />{t('pp.retry')}</button>
        </div>
      ) : loading || !panel ? (
        <div className="space-y-3 p-5" role="status" aria-label={t('pp.loading')}>
          <Skeleton className="h-12" /><Skeleton className="h-28" /><Skeleton className="h-16" /><Skeleton className="h-16" /><Skeleton className="h-16" />
        </div>
      ) : (
        <>
          <div className="shrink-0 border-b border-navy-100 bg-white px-4 py-3 sm:px-5">
            <Segmented<Section> label={t('pp.tabs.label')} value={section} onChange={setSection} className="shadow-none" options={[
              { value: 'trainees', label: t('pp.tabs.trainees'), icon: <Users className="hidden size-4 sm:block" />, badge: count(panel.counts.trainees) },
              { value: 'trainers', label: t('pp.tabs.trainers'), icon: <GraduationCap className="hidden size-4 sm:block" />, badge: count(panel.counts.trainers) },
              { value: 'kits', label: t('pp.tabs.kits'), icon: <Library className="hidden size-4 sm:block" />, badge: count(panel.counts.kits) },
            ]} />
          </div>
          <div className="flex-1 overflow-y-auto overscroll-contain px-4 py-4 sm:px-5" role="tabpanel">
            {readOnly && <p className="mb-4 rounded-2xl bg-white px-4 py-3 text-xs leading-6 text-slate-600 ring-1 ring-navy-100">{t('pp.readOnly')}</p>}
            {section === 'trainees' && <TraineesPane panel={panel} refresh={() => void refetch()} touch={touch} />}
            {section === 'trainers' && <TrainersPane panel={panel} put={put} touch={touch} />}
            {section === 'kits' && <KitsPane panel={panel} put={put} touch={touch} />}
          </div>
        </>
      )}
    </Drawer>
  )
}
