import { keepPreviousData } from '@tanstack/react-query'
import clsx from 'clsx'
import { GraduationCap, ShieldCheck, UserRoundSearch } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { Avatar, Badge, Button, Modal } from '@/components/ui'
import { Segmented } from '@/components/ui/Segmented'
import { useGet } from '@/hooks/useApi'
import { api, errorMessage } from '@/lib/api'
import { useAuth } from '@/lib/auth'
import { fmt } from '@/lib/format'
import { toast } from '@/lib/toast'
import { useDebounced } from '../notifications/shared'
import { Nothing, Rows, SearchBox } from './panel/parts'

type Candidate = { id: string; name: string; email: string | null; roles: string[]; current: boolean; coordinator: boolean; groups: number }
type Found = { id: string; name: string; title: string | null; organization: string | null; photo_url: string | null }
type How = 'programme' | 'group'
type Role = 'lead' | 'assistant'
const fine = () => window.matchMedia('(pointer: fine)').matches

/**
 * Choosing the supervisor of a group. With nothing typed it offers the people already close to the group (its own
 * supervisor, the programme's coordinator, the supervisors of its sister groups); a name or an e-mail finds the rest,
 * read however it is typed. Each is shown with how many groups they already supervise.
 */
export function SupervisorDialog({ group, onClose, onDone }: { group: { id: string; title: string } | null; onClose: () => void; onDone: () => void }) {
  const { t } = useTranslation()
  const [q, setQ] = useState('')
  const term = useDebounced(q.trim(), 300)
  const asked = term.length >= 2 ? term : ''
  const found = useGet<{ data: Candidate[] }>(group ? `/admin/groups/${group.id}/supervisor-search` : null, asked ? { q: asked } : undefined, { staleTime: 0, retry: false, placeholderData: keepPreviousData })
  const [busy, setBusy] = useState<string | null>(null)
  if (!group) return null
  const rows = found.data?.data ?? []
  const close = () => { setQ(''); onClose() }
  const pick = async (c: Candidate) => {
    setBusy(c.id)
    try {
      await api.put(`/admin/groups/${group.id}/supervisor`, { user_id: c.id })
      toast(t('groups.people.supervisorSet', { name: c.name })); onDone(); close()
    } catch (e) { toast(errorMessage(e), 'error') } finally { setBusy(null) }
  }

  return (
    <Modal open onClose={close} title={t('groups.people.supervisorDialog.title', { group: group.title })}>
      <div className="space-y-3">
        <SearchBox value={q} onChange={setQ} placeholder={t('groups.people.supervisorDialog.placeholder')} clearLabel={t('groups.cancel')} busy={found.isFetching} autoFocus={fine()} />
        {!asked && rows.length > 0 && <p className="px-1 text-[11px] font-bold text-slate-500">{t('groups.people.supervisorDialog.suggested')}</p>}
        {found.isLoading ? <p className="px-1 text-xs text-slate-500" role="status">{t('groups.people.supervisorDialog.searching')}</p>
          : rows.length === 0 ? <Nothing icon={<ShieldCheck className="size-5" />} title={t('groups.people.supervisorDialog.none')} hint={t('groups.people.supervisorDialog.noneHint')} />
            : (
              <Rows className="max-h-[22rem] overflow-y-auto">
                {rows.map((c) => (
                  <li key={c.id} className="flex flex-wrap items-center gap-x-3 gap-y-2 p-3">
                    <Avatar name={c.name} size={38} />
                    <div className="min-w-0 flex-[1_1_12rem]">
                      <div className="truncate text-sm font-bold text-navy-900">{c.name}</div>
                      <div className="truncate text-[11px] leading-5 text-slate-500">{c.roles.join(' · ')}{c.email && <> · <span dir="ltr">{c.email}</span></>}</div>
                      <div className="mt-1 flex flex-wrap gap-1.5 empty:hidden">
                        {c.coordinator && <Badge color="gold" className="font-normal">{t('groups.people.coordinator')}</Badge>}
                        {c.groups > 0 && <Badge color="navy" className="font-normal">{t('groups.people.supervisorDialog.load', { n: fmt.number(c.groups) })}</Badge>}
                      </div>
                    </div>
                    {c.current ? <Badge color="green">{t('groups.people.supervisorDialog.current')}</Badge>
                      : <Button size="sm" variant="gold" loading={busy === c.id} disabled={busy !== null} onClick={() => void pick(c)}>{t('groups.people.supervisorDialog.pick')}</Button>}
                  </li>
                ))}
              </Rows>
            )}
      </div>
    </Modal>
  )
}

/**
 * Adding a trainer to a group, in one of the two ways the platform has: as a trainer of the programme (at once, and of
 * every group of it), or as a proposal for this group alone (the trainer fills in the assignment form, then it is
 * approved). Each way is offered to whoever holds its right.
 */
export function AddTrainerDialog({ group, programId, several, inGroup, onClose, onDone }: {
  group: { id: string; title: string } | null; programId: string; several: boolean; inGroup: string[]; onClose: () => void; onDone: () => void
}) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const ways: How[] = [...(can('programs.manage') ? ['programme' as const] : []), ...(can('groups.manage') ? ['group' as const] : [])]
  const [how, setHow] = useState<How>(ways[0] ?? 'group')
  const [role, setRole] = useState<Role>('lead')
  const [hours, setHours] = useState('')
  const [q, setQ] = useState('')
  const term = useDebounced(q.trim(), 300)
  const searching = !!group && term.length >= 2
  const found = useGet<{ data: Found[] }>(searching ? '/admin/trainers' : null, { q: term, status: 'active', per_page: 8 }, { staleTime: 30_000, retry: false, placeholderData: keepPreviousData })
  const [busy, setBusy] = useState<string | null>(null)
  const [added, setAdded] = useState<string[]>([])
  if (!group) return null
  const close = () => { setQ(''); setAdded([]); setHours(''); onClose() }
  const add = async (x: Found) => {
    setBusy(x.id)
    try {
      if (how === 'programme') await api.post(`/admin/programs/${programId}/trainers`, { trainer_id: x.id, role })
      else await api.post(`/admin/groups/${group.id}/trainers`, { trainer_id: x.id, role, hours: Number(hours) || 0 })
      toast(t(how === 'programme' ? 'groups.people.trainerDialog.added' : 'groups.people.trainerDialog.proposed', { name: x.name }))
      setAdded((a) => [...a, x.id]); onDone()
    } catch (e) { toast(errorMessage(e), 'error') } finally { setBusy(null) }
  }
  const rows = searching ? found.data?.data ?? [] : []

  return (
    <Modal open onClose={close} title={t('groups.people.trainerDialog.title', { group: group.title })}>
      <div className="space-y-4">
        {ways.length > 1 && (
          <div>
            <Segmented<How> label={t('groups.people.trainerDialog.how')} value={how} onChange={setHow} options={[{ value: 'programme', label: t('groups.people.trainerDialog.programme') }, { value: 'group', label: t('groups.people.trainerDialog.group') }]} />
          </div>
        )}
        <p className="rounded-xl bg-ivory px-3 py-2 text-xs leading-6 text-slate-600">{t(how === 'programme' ? (several ? 'groups.people.trainerDialog.programmeHintAll' : 'groups.people.trainerDialog.programmeHint') : 'groups.people.trainerDialog.groupHint')}</p>
        <div className="flex flex-wrap items-end gap-3">
          <Segmented<Role> label={t('groups.trainers.role')} value={role} onChange={setRole} options={[{ value: 'lead', label: t('groups.trainers.lead') }, { value: 'assistant', label: t('groups.trainers.assistant') }]} className="min-w-48 flex-1" />
          {how === 'group' && (
            <label className="block text-xs font-bold text-slate-600">{t('groups.people.trainerDialog.hours')}
              <input type="number" min={0} inputMode="decimal" className="input mt-1 h-11 w-28" value={hours} onChange={(e) => setHours(e.target.value)} />
            </label>
          )}
        </div>
        <SearchBox value={q} onChange={setQ} placeholder={t('groups.people.trainerDialog.placeholder')} clearLabel={t('groups.cancel')} busy={searching && found.isFetching} autoFocus={fine()} />
        {!searching ? <p className="px-1 text-xs text-slate-500">{t('groups.people.trainerDialog.start')}</p>
          : found.isLoading ? <p className="px-1 text-xs text-slate-500" role="status">{t('groups.people.supervisorDialog.searching')}</p>
            : rows.length === 0 ? (
              <Nothing icon={<UserRoundSearch className="size-5" />} title={t('groups.people.trainerDialog.none')} hint={t('groups.people.trainerDialog.noneHint')}
                action={can('trainers.manage') && <Link to="/admin/trainers" className="text-xs font-bold text-navy-800 underline underline-offset-4">{t('groups.people.trainerDialog.registry')}</Link>} />
            ) : (
              <Rows className="max-h-80 overflow-y-auto">
                {rows.map((x) => {
                  const there = inGroup.includes(x.id) || added.includes(x.id)
                  return (
                    <li key={x.id} className={clsx('flex flex-wrap items-center gap-x-3 gap-y-2 p-3', added.includes(x.id) && 'sheet-row-new')}>
                      <Avatar name={x.name} src={x.photo_url} size={38} />
                      <div className="min-w-0 flex-[1_1_12rem]">
                        <div className="truncate text-sm font-bold text-navy-900">{x.name}</div>
                        <div className="truncate text-[11px] leading-5 text-slate-500">{[x.title, x.organization].filter(Boolean).join(' · ')}</div>
                      </div>
                      {there ? <Badge color="green" className="font-normal">{t('groups.people.trainerDialog.inGroup')}</Badge>
                        : <Button size="sm" variant="gold" icon={<GraduationCap className="size-4" />} loading={busy === x.id} disabled={busy !== null} onClick={() => void add(x)}>{t(how === 'programme' ? 'groups.people.trainerDialog.add' : 'groups.people.trainerDialog.propose')}</Button>}
                    </li>
                  )
                })}
              </Rows>
            )}
      </div>
    </Modal>
  )
}
