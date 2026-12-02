import clsx from 'clsx'
import { BellRing, CheckCheck, CircleSlash, Eye, GraduationCap, Hourglass, Mail, MessageSquare, MonitorSmartphone, ShieldCheck, Smartphone, Users } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { Avatar, Badge, Card, ErrorState, Spinner } from '@/components/ui'
import { Segmented } from '@/components/ui/Segmented'
import { useGet } from '@/hooks/useApi'
import { fmt, intlLocale } from '@/lib/format'
import { relativeTime } from '@/lib/relativeTime'
import type { Program } from '@/lib/types'
import DeliveriesTab from '../communication/DeliveriesTab'

type Channel = { channel: string; status: string; reason: string | null; at: string | null }
type Row = {
  id: string; role: 'trainee' | 'trainer' | 'supervisor'; name: string; group: string | null; group_id: string; outcome: 'notified' | 'no_account' | 'switched_off'; at: string | null
  notification: { id: string; type: string; title: string; body: string | null; read_at: string | null } | null
  channels: Channel[]; reported: { to: string | null; at: string | null } | false | null; meta: { trainers: number; trainees: number; not_notified: number } | null
}
type Log = {
  summary: { trainees: number; trainers: number; supervisor_notices: number; notified: number; not_notified: number; read: number; unreported: number }
  rows: Row[]; waiting: { group_id: string; group: string | null; reason: string; count: number }[]; now: string
}
type Show = 'all' | 'trainee' | 'trainer' | 'supervisor' | 'missed'

/** How often the log is read again: it is watched while approvals are being made. */
const EVERY_MS = 8000
const ROLE_ICON = { trainee: Users, trainer: GraduationCap, supervisor: ShieldCheck } as const
const CHANNEL_ICON: Record<string, typeof Mail> = { in_app: MonitorSmartphone, push: Smartphone, email: Mail, sms: MessageSquare, teams: MessageSquare }
const tone = (status: string) => (status === 'read' ? 'green' : status === 'delivered' || status === 'sent' ? 'navy' : status === 'failed' ? 'red' : status === 'queued' ? 'gold' : 'gray') as 'green' | 'navy' | 'red' | 'gold' | 'gray'

function Tile({ icon, label, value, className }: { icon: ReactNode; label: string; value: number; className: string }) {
  return (
    <div className={clsx('flex min-w-0 flex-1 basis-40 items-center gap-3 rounded-2xl px-3.5 py-3 ring-1 ring-inset', className)}>
      <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-white/80">{icon}</span>
      <span className="min-w-0"><span className="block text-[11px] font-bold opacity-80">{label}</span><span className="block font-display text-2xl font-bold leading-7 tabular-nums">{fmt.number(value)}</span></span>
    </div>
  )
}

/**
 * «سجل الإشعارات» of a programme: who was told when its people were approved — each trainee, each trainer, then the
 * supervisor — how the notification fared on every channel, and who could not be told and why. It reads itself again
 * every few seconds, so an approval made in another window shows here without a refresh. Under it, every notification
 * of the programme, of any kind.
 */
export default function ProgramNoticeLog({ program }: { program: Program }) {
  const { t } = useTranslation()
  const [show, setShow] = useState<Show>('all')
  const res = useGet<{ data: Log }>(`/admin/programs/${program.id}/approval-notices`, undefined, { staleTime: 0, refetchInterval: EVERY_MS })
  if (res.isLoading) return <Spinner />
  if (res.error || !res.data) return <ErrorState error={res.error} onRetry={() => void res.refetch()} />
  const log = res.data.data
  const now = new Date(log.now)
  const rows = log.rows.filter((r) => (show === 'all' ? true : show === 'missed' ? r.outcome !== 'notified' || r.channels.some((c) => c.status === 'failed' || c.status === 'skipped') : r.role === show))
  const counts: Record<Show, number> = {
    all: log.rows.length, trainee: log.summary.trainees, trainer: log.summary.trainers, supervisor: log.summary.supervisor_notices,
    missed: log.rows.filter((r) => r.outcome !== 'notified' || r.channels.some((c) => c.status === 'failed' || c.status === 'skipped')).length,
  }

  return (
    <div className="space-y-5">
      <Card className="space-y-4">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0">
            <h3 className="flex items-center gap-2 font-bold text-navy-900"><BellRing className="size-5 text-gold-600" />{t('noticeLog.title')}</h3>
            <p className="mt-1 max-w-3xl text-sm leading-6 text-slate-600">{t('noticeLog.hint')}</p>
          </div>
          <span className="inline-flex items-center gap-2 rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-800 ring-1 ring-inset ring-emerald-600/15" role="status">
            <span className={clsx('size-2 rounded-full bg-emerald-500', res.isFetching ? 'motion-safe:animate-ping' : 'motion-safe:animate-pulse')} />{t('noticeLog.live')}
            <span className="font-normal text-emerald-900/70">{t('noticeLog.updated', { time: fmt.time(log.now) })}</span>
          </span>
        </div>
        <div className="flex flex-wrap gap-3">
          <Tile className="bg-navy-900 text-white ring-navy-900" icon={<CheckCheck className="size-5 text-navy-900" />} label={t('noticeLog.tiles.notified')} value={log.summary.notified} />
          <Tile className="bg-emerald-50 text-emerald-900 ring-emerald-600/15" icon={<Eye className="size-5 text-emerald-700" />} label={t('noticeLog.tiles.read')} value={log.summary.read} />
          <Tile className={log.summary.not_notified ? 'bg-red-50 text-red-900 ring-red-600/20' : 'bg-ivory text-slate-700 ring-navy-100'} icon={<CircleSlash className={clsx('size-5', log.summary.not_notified ? 'text-red-700' : 'text-slate-500')} />} label={t('noticeLog.tiles.missed')} value={log.summary.not_notified} />
          <Tile className={log.summary.unreported ? 'bg-gold-100 text-gold-900 ring-gold-300' : 'bg-ivory text-slate-700 ring-navy-100'} icon={<Hourglass className={clsx('size-5', log.summary.unreported ? 'text-gold-700' : 'text-slate-500')} />} label={t('noticeLog.tiles.unreported')} value={log.summary.unreported} />
        </div>
        {log.waiting.map((w) => (
          <p key={w.group_id} className="flex items-start gap-2 rounded-xl bg-gold-50 px-3.5 py-2.5 text-xs leading-6 text-gold-900 ring-1 ring-inset ring-gold-300">
            <Hourglass className="mt-1 size-4 shrink-0" /><span><b>{w.group}</b>: {t(`noticeLog.waiting.${w.reason}`, { n: fmt.number(w.count) })}</span>
          </p>
        ))}
      </Card>

      <Card padded={false}>
        <div className="border-b border-navy-100 p-4">
          <Segmented<Show> label={t('noticeLog.show.label')} value={show} onChange={setShow} className="max-w-3xl"
            options={(['all', 'trainee', 'trainer', 'supervisor', 'missed'] as const).map((k) => ({ value: k, label: t(`noticeLog.show.${k}`), badge: <span className="rounded-full bg-white/25 px-1.5 text-[11px] tabular-nums">{fmt.number(counts[k])}</span> }))} />
        </div>
        {rows.length === 0 ? <p className="p-8 text-center text-sm text-slate-500">{t(log.rows.length ? 'noticeLog.noneShown' : 'noticeLog.none')}</p> : (
          <ul className="divide-y divide-navy-50">
            {rows.map((r) => {
              const Icon = ROLE_ICON[r.role]
              return (
                <li key={r.id} className="flex flex-wrap items-start gap-x-4 gap-y-2 p-4">
                  <Avatar name={r.name} size={40} />
                  <div className="min-w-0 flex-[1_1_16rem]">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="text-sm font-bold text-navy-900">{r.name}</span>
                      <Badge color={r.role === 'supervisor' ? 'gold' : 'navy'} className="font-normal"><Icon className="size-3" />{t(`noticeLog.role.${r.role}`)}</Badge>
                      {r.group && <span className="text-[11px] text-slate-500">{r.group}</span>}
                    </div>
                    {r.notification ? (
                      <p className="mt-1 text-xs leading-6 text-slate-600"><b className="text-navy-900">{r.notification.title}</b>{r.notification.body ? ` — ${r.notification.body}` : ''}</p>
                    ) : <p className="mt-1 inline-flex items-center gap-1.5 text-xs font-bold leading-6 text-red-700"><CircleSlash className="size-3.5" />{t(`noticeLog.outcome.${r.outcome}`)}</p>}
                    {r.role !== 'supervisor' && (
                      <p className="mt-1 text-[11px] leading-5 text-slate-500">
                        {r.reported ? t('noticeLog.reported', { name: r.reported.to ?? '—', when: r.reported.at ? relativeTime(r.reported.at, now, intlLocale()) : '' }) : t('noticeLog.notReported')}
                      </p>
                    )}
                  </div>
                  <div className="flex flex-[1_1_14rem] flex-wrap items-center gap-1.5 sm:justify-end">
                    {r.channels.map((c) => {
                      const ChannelIcon = CHANNEL_ICON[c.channel] ?? BellRing
                      return (
                        <span key={c.channel} title={c.reason ? String(t(`noticeLog.reason.${c.reason}`, { defaultValue: c.reason })) : undefined}>
                          <Badge color={tone(c.status)} className="font-normal"><ChannelIcon className="size-3" />{t(`comm.channels.${c.channel}`, { defaultValue: c.channel })}: {t(`comm.status.${c.status}`)}{c.reason ? ` · ${t(`noticeLog.reason.${c.reason}`, { defaultValue: c.reason })}` : ''}</Badge>
                        </span>
                      )
                    })}
                    {r.at && <span className="basis-full text-[11px] tabular-nums text-slate-400 sm:text-end" title={fmt.dateTime(r.at)}>{relativeTime(r.at, now, intlLocale())}</span>}
                  </div>
                </li>
              )
            })}
          </ul>
        )}
      </Card>

      <div>
        <h3 className="mb-1 font-bold text-navy-900">{t('noticeLog.everything')}</h3>
        <p className="mb-3 text-sm text-slate-600">{t('noticeLog.everythingHint')}</p>
        <DeliveriesTab initial={{ program_id: program.id }} live />
      </div>
    </div>
  )
}
