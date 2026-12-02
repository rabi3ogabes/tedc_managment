import clsx from 'clsx'
import { ArrowRight, BellRing, CheckCheck, ChevronLeft, CircleSlash, Eye, GraduationCap, Hourglass, Layers, Search, SquareArrowOutUpRight, Users } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { Link, useSearchParams } from 'react-router-dom'
import { Card, Empty, ErrorState, PageHeader, Spinner, StatusBadge } from '@/components/ui'
import { Segmented } from '@/components/ui/Segmented'
import { useGet } from '@/hooks/useApi'
import { matchesArabic } from '@/lib/arabic'
import { fmt, intlLocale } from '@/lib/format'
import { relativeTime } from '@/lib/relativeTime'
import DeliveriesTab from './communication/DeliveriesTab'
import ProgramNoticeLog, { Tile } from './program/ProgramNoticeLog'

type ProgramRow = {
  id: string; code: string | null; title: string; status: string; trainees: number; trainers: number; supervisor_notices: number
  notified: number; read: number; not_notified: number; unreported: number; last_at: string | null
}
type Overview = { summary: { programs: number; notified: number; read: number; not_notified: number; unreported: number }; programs: ProgramRow[]; now: string }
type Part = 'approvals' | 'all'
type Only = 'every' | 'missed' | 'waiting'

/** How often the list is read again: it is watched while approvals are being made. */
const EVERY_MS = 10_000

function Count({ icon, label, value, tone }: { icon: ReactNode; label: string; value: number; tone?: 'red' | 'gold' }) {
  const lit = value > 0 && tone
  return (
    <span className={clsx('inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs ring-1 ring-inset', lit === 'red' ? 'bg-red-50 font-bold text-red-800 ring-red-600/20' : lit === 'gold' ? 'bg-gold-100 font-bold text-gold-900 ring-gold-300' : 'bg-ivory text-slate-600 ring-navy-100')}>
      {icon}<span>{label}</span><span className="font-bold tabular-nums text-navy-900">{fmt.number(value)}</span>
    </span>
  )
}

/**
 * «سجل الإشعارات» of the side menu: who was told and who was not, across programmes.
 *
 * It opens on the programmes whose people were approved — the newest approval first, each with how many were told, read
 * it, could not be told, and still wait to reach the supervisor — and a programme opens the same log its own page
 * shows (who, which notice, every channel). The second part is every notification the platform sent, of any kind.
 * Both read themselves again every few seconds. The part and the programme are kept in the address, so a view can be
 * sent to somebody and survives a refresh.
 */
export default function NotificationLog() {
  const { t } = useTranslation()
  const [params, setParams] = useSearchParams()
  const programId = params.get('program')
  const part: Part = params.get('part') === 'all' ? 'all' : 'approvals'
  const [q, setQ] = useState('')
  const [only, setOnly] = useState<Only>('every')
  const res = useGet<{ data: Overview }>('/admin/notifications/approval-notices', undefined, { staleTime: 0, refetchInterval: EVERY_MS })
  const data = res.data?.data
  const go = (next: Record<string, string | null>) => {
    const p = new URLSearchParams(params)
    for (const [k, v] of Object.entries(next)) { if (v) p.set(k, v); else p.delete(k) }
    setParams(p)
  }
  const header = (
    <PageHeader title={<span className="flex items-center gap-3"><span className="grid size-11 place-items-center rounded-2xl bg-navy-900 text-gold-300"><BellRing className="size-5" /></span>{t('noticeLog.nav')}</span>}
      subtitle={t('noticeLog.page.subtitle')} />
  )

  // One programme: the log its own page shows, with the way back.
  if (programId) {
    const program = data?.programs.find((p) => p.id === programId)
    return (
      <div className="space-y-5 pb-6">
        {header}
        <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
          <button type="button" onClick={() => go({ program: null })} className="inline-flex min-h-11 items-center gap-1.5 rounded-xl bg-white px-3.5 text-sm font-bold text-navy-900 ring-1 ring-inset ring-navy-100 transition hover:bg-ivory focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gold-500">
            <ArrowRight className="size-4 ltr:rotate-180" />{t('noticeLog.page.back')}
          </button>
          {program && (
            <div className="min-w-0 flex-1">
              <div className="flex flex-wrap items-center gap-2"><h2 className="truncate text-lg font-bold text-navy-900">{program.title}</h2><StatusBadge status={program.status} /></div>
              {program.code && <p className="text-xs tabular-nums text-slate-500" dir="ltr">{program.code}</p>}
            </div>
          )}
          <Link to={`/admin/programs/${programId}`} className="ms-auto inline-flex min-h-11 items-center gap-1.5 text-sm font-bold text-link hover:underline">
            {t('noticeLog.page.openProgram')}<SquareArrowOutUpRight className="size-4 rtl:-scale-x-100" />
          </Link>
        </div>
        <ProgramNoticeLog key={programId} programId={programId} />
      </div>
    )
  }

  const shown = (data?.programs ?? []).filter((p) => (only === 'missed' ? p.not_notified > 0 : only === 'waiting' ? p.unreported > 0 : true) && (!q.trim() || matchesArabic(`${p.title} ${p.code ?? ''}`, q)))
  // The server's clock, so «منذ دقيقتين» is right on a machine whose own clock is not (rows are drawn only once it is known).
  const now = new Date(data?.now ?? 0)

  return (
    <div className="space-y-5 pb-6">
      {header}
      <Segmented<Part> label={t('noticeLog.page.parts.label')} value={part} onChange={(v) => go({ part: v === 'all' ? 'all' : null })} className="max-w-xl"
        options={[{ value: 'approvals', label: t('noticeLog.page.parts.approvals') }, { value: 'all', label: t('noticeLog.page.parts.all') }]} />

      {part === 'all' ? (
        <div>
          <p className="mb-3 max-w-3xl text-sm leading-6 text-slate-600">{t('noticeLog.page.allHint')}</p>
          <DeliveriesTab live />
        </div>
      ) : res.isLoading ? <Spinner /> : res.error || !data ? <ErrorState error={res.error} onRetry={() => void res.refetch()} /> : (
        <>
          <Card className="space-y-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
              <p className="max-w-3xl text-sm leading-6 text-slate-600">{t('noticeLog.hint')}</p>
              <span className="inline-flex items-center gap-2 rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-800 ring-1 ring-inset ring-emerald-600/15" role="status">
                <span className={clsx('size-2 rounded-full bg-emerald-500', res.isFetching ? 'motion-safe:animate-ping' : 'motion-safe:animate-pulse')} />{t('noticeLog.live')}
                <span className="font-normal text-emerald-900/70">{t('noticeLog.updated', { time: fmt.time(data.now) })}</span>
              </span>
            </div>
            <div className="grid grid-cols-2 gap-3 sm:flex sm:flex-wrap">
              <Tile className="bg-white text-navy-900 ring-navy-100" icon={<Layers className="size-5 text-gold-700" />} label={t('noticeLog.page.programs')} value={data.summary.programs} />
              <Tile className="bg-navy-900 text-white ring-navy-900" icon={<CheckCheck className="size-5 text-navy-900" />} label={t('noticeLog.tiles.notified')} value={data.summary.notified} />
              <Tile className="bg-emerald-50 text-emerald-900 ring-emerald-600/15" icon={<Eye className="size-5 text-emerald-700" />} label={t('noticeLog.tiles.read')} value={data.summary.read} />
              <Tile className={data.summary.not_notified ? 'bg-red-50 text-red-900 ring-red-600/20' : 'bg-ivory text-slate-700 ring-navy-100'} icon={<CircleSlash className={clsx('size-5', data.summary.not_notified ? 'text-red-700' : 'text-slate-500')} />} label={t('noticeLog.tiles.missed')} value={data.summary.not_notified} />
              <Tile className={data.summary.unreported ? 'bg-gold-100 text-gold-900 ring-gold-300' : 'bg-ivory text-slate-700 ring-navy-100'} icon={<Hourglass className={clsx('size-5', data.summary.unreported ? 'text-gold-700' : 'text-slate-500')} />} label={t('noticeLog.tiles.unreported')} value={data.summary.unreported} />
            </div>
          </Card>

          <Card padded={false}>
            <div className="flex flex-wrap items-center gap-3 border-b border-navy-100 p-4">
              <label className="relative min-w-0 flex-[1_1_18rem]">
                <span className="sr-only">{t('noticeLog.page.search')}</span>
                <Search className="pointer-events-none absolute start-3.5 top-1/2 size-4 -translate-y-1/2 text-slate-400" />
                <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={String(t('noticeLog.page.search'))}
                  className="min-h-11 w-full rounded-xl border border-navy-100 bg-white ps-10 pe-3 text-sm outline-none transition focus:border-gold-500 focus:ring-2 focus:ring-gold-500/20" />
              </label>
              <Segmented<Only> label={t('noticeLog.show.label')} value={only} onChange={setOnly} className="flex-[1_1_22rem]"
                options={(['every', 'missed', 'waiting'] as const).map((k) => ({ value: k, label: t(`noticeLog.page.only.${k}`) }))} />
            </div>
            {shown.length === 0 ? <Empty text={String(t(data.programs.length ? 'noticeLog.page.noneFound' : 'noticeLog.page.none'))} icon={<BellRing className="size-6" />} /> : (
              <ul className="divide-y divide-navy-50">
                {shown.map((p) => (
                  <li key={p.id}>
                    <Link to={`/admin/notification-log?program=${p.id}`} aria-label={String(t('noticeLog.page.openLog', { name: p.title }))}
                      className="group flex flex-wrap items-center gap-x-4 gap-y-3 p-4 transition-colors hover:bg-ivory/70 focus-visible:bg-ivory focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-gold-500">
                      <div className="min-w-0 flex-[1_1_18rem]">
                        <div className="flex flex-wrap items-center gap-2"><span className="text-sm font-bold text-navy-900">{p.title}</span><StatusBadge status={p.status} /></div>
                        <p className="mt-1 flex flex-wrap gap-x-3 text-[11px] text-slate-500">
                          {p.code && <span className="tabular-nums" dir="ltr">{p.code}</span>}
                          {p.last_at && <span title={fmt.dateTime(p.last_at)}>{t('noticeLog.page.last', { when: relativeTime(p.last_at, now, intlLocale()) })}</span>}
                        </p>
                      </div>
                      <div className="flex flex-[2_1_24rem] flex-wrap items-center gap-1.5 sm:justify-end">
                        <Count icon={<Users className="size-3.5 text-slate-400" />} label={t('noticeLog.show.trainee')} value={p.trainees} />
                        <Count icon={<GraduationCap className="size-3.5 text-slate-400" />} label={t('noticeLog.show.trainer')} value={p.trainers} />
                        <Count icon={<CheckCheck className="size-3.5 text-slate-400" />} label={t('noticeLog.tiles.notified')} value={p.notified} />
                        <Count icon={<Eye className="size-3.5 text-slate-400" />} label={t('noticeLog.page.readShort')} value={p.read} />
                        <Count icon={<CircleSlash className="size-3.5" />} label={t('noticeLog.tiles.missed')} value={p.not_notified} tone="red" />
                        <Count icon={<Hourglass className="size-3.5" />} label={t('noticeLog.page.waitingShort')} value={p.unreported} tone="gold" />
                      </div>
                      <ChevronLeft className="hidden size-5 shrink-0 text-slate-300 transition-transform sm:block group-hover:-translate-x-0.5 ltr:rotate-180 ltr:group-hover:translate-x-0.5" />
                    </Link>
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </>
      )}
    </div>
  )
}
