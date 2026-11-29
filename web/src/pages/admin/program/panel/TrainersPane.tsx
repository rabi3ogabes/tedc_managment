import { keepPreviousData } from '@tanstack/react-query'
import { GraduationCap, Info, Trash2, UserRoundSearch } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { Avatar, Badge, Button } from '@/components/ui'
import { useGet } from '@/hooks/useApi'
import { api, errorMessage } from '@/lib/api'
import { useAuth } from '@/lib/auth'
import { dialogs } from '@/lib/dialogs'
import { fmt } from '@/lib/format'
import { toast } from '@/lib/toast'
import { useDebounced } from '../../notifications/shared'
import type { Panel, PanelTrainer } from './panelData'
import { Nothing, PaneHeading, RowButton, Rows, SearchBox } from './parts'

type Found = { id: string; name: string; title: string | null; organization: string | null; is_external: boolean; photo_url: string | null }
type Role = 'lead' | 'assistant'
const GROUP_TONE = { proposed: 'amber', approved: 'green', rejected: 'red' } as const

/**
 * Who trains the programme. A trainer named on the programme itself is added, given another role or removed here; one who
 * came through a group or a session is listed with how, because that is decided where the group and the session are.
 */
export default function TrainersPane({ panel, put, touch }: { panel: Panel; put: (p: Panel) => void; touch: () => void }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const pid = panel.program.id
  const manage = panel.can.manage_trainers
  const [q, setQ] = useState('')
  const term = useDebounced(q.trim(), 300)
  const searching = manage && term.length >= 2
  const found = useGet<{ data: Found[] }>(searching ? '/admin/trainers' : null, { q: term, status: 'active', per_page: 8 }, { staleTime: 30_000, retry: false, placeholderData: keepPreviousData })
  const [busy, setBusy] = useState<string | null>(null)
  const [fresh, setFresh] = useState<string | null>(null)
  const onProgram = new Set(panel.trainers.filter((x) => x.on_program).map((x) => x.id))

  const send = async (key: string, call: () => Promise<{ data: { data: Panel } }>, said: string) => {
    setBusy(key)
    try { put((await call()).data.data); touch(); toast(said); return true } catch (e) { toast(errorMessage(e), 'error'); return false } finally { setBusy(null) }
  }
  const add = async (x: Found, role: Role) => {
    if (await send(`${x.id}:${role}`, () => api.post(`/admin/programs/${pid}/trainers`, { trainer_id: x.id, role }), t('pp.trainers.added', { name: x.name }))) { setFresh(x.id); setQ('') }
  }
  const setRole = (x: PanelTrainer, role: Role) => void send(x.id, () => api.patch(`/admin/programs/${pid}/trainers/${x.id}`, { role }), t('pp.trainers.roleSaved'))
  const remove = async (x: PanelTrainer) => {
    if (!await dialogs.confirm(x.sessions > 0 ? t('pp.trainers.confirmRemoveSessions', { name: x.name, n: fmt.number(x.sessions) }) : t('pp.trainers.confirmRemove', { name: x.name }))) return
    void send(x.id, () => api.delete(`/admin/programs/${pid}/trainers/${x.id}`), t('pp.trainers.removed', { name: x.name }))
  }

  return (
    <div className="space-y-6">
      {manage && (
        <section>
          <PaneHeading>{t('pp.trainers.find')}</PaneHeading>
          <div className="space-y-2.5">
            <SearchBox value={q} onChange={setQ} placeholder={t('pp.trainers.placeholder')} clearLabel={t('pp.trainees.cancel')} busy={searching && found.isFetching} autoFocus={window.matchMedia('(pointer: fine)').matches} />
            {searching && (found.isLoading ? <p className="px-1 text-xs text-slate-500" role="status">{t('pp.trainers.searching')}</p>
              : (found.data?.data.length ?? 0) === 0 ? (
                <Nothing icon={<UserRoundSearch className="size-5" />} title={t('pp.trainers.none')} hint={t('pp.trainers.noneHint')}
                  action={can('trainers.manage') && <Link to="/admin/trainers" className="text-xs font-bold text-navy-800 underline underline-offset-4">{t('pp.trainers.registry')}</Link>} />
              ) : (
                <Rows>
                  {found.data!.data.map((x) => (
                    <li key={x.id} className="flex flex-wrap items-center gap-3 p-3">
                      <Avatar name={x.name} src={x.photo_url} size={38} />
                      <div className="min-w-0 flex-1">
                        <div className="truncate text-sm font-bold text-navy-900">{x.name}</div>
                        <div className="truncate text-[11px] leading-5 text-slate-500">{[x.title, x.organization].filter(Boolean).join(' · ')}</div>
                      </div>
                      {onProgram.has(x.id) ? <Badge color="green" className="font-normal">{t('pp.trainers.onProgram')}</Badge> : (
                        <div className="flex gap-1.5">
                          <Button size="sm" variant="gold" loading={busy === `${x.id}:lead`} disabled={busy !== null} onClick={() => void add(x, 'lead')}>{t('pp.trainers.asLead')}</Button>
                          <Button size="sm" variant="outline" loading={busy === `${x.id}:assistant`} disabled={busy !== null} onClick={() => void add(x, 'assistant')}>{t('pp.trainers.asAssistant')}</Button>
                        </div>
                      )}
                    </li>
                  ))}
                </Rows>
              ))}
          </div>
        </section>
      )}

      <section>
        <PaneHeading>{t('pp.trainers.list')}</PaneHeading>
        {panel.trainers.length === 0 ? <Nothing icon={<GraduationCap className="size-5" />} title={t('pp.trainers.empty')} hint={manage ? t('pp.trainers.emptyHint') : undefined} /> : (
          <Rows>
            {panel.trainers.map((x) => (
              <li key={x.id} className={x.id === fresh ? 'sheet-row-new p-3' : 'p-3'}>
                <div className="flex items-center gap-3">
                  <Avatar name={x.name} src={x.photo_url} size={42} />
                  <div className="min-w-0 flex-1">
                    <div className="truncate text-sm font-bold text-navy-900">{x.name}</div>
                    <div className="truncate text-[11px] leading-5 text-slate-500">{[x.title, x.organization].filter(Boolean).join(' · ')}</div>
                  </div>
                  {x.on_program && (manage ? (
                    <select aria-label={t('pp.trainers.role', { name: x.name })} className="input h-10 w-auto py-0 pe-8 text-xs font-bold" value={x.role ?? 'lead'} disabled={busy !== null} onChange={(e) => setRole(x, e.target.value as Role)}>
                      <option value="lead">{t('pp.trainers.lead')}</option><option value="assistant">{t('pp.trainers.assistant')}</option>
                    </select>
                  ) : <Badge color={x.role === 'assistant' ? 'gray' : 'navy'}>{t(`pp.trainers.${x.role ?? 'lead'}`)}</Badge>)}
                  {x.on_program && manage && <RowButton danger label={t('pp.trainers.remove', { name: x.name })} busy={busy === x.id} onClick={() => void remove(x)}><Trash2 className="size-4" /></RowButton>}
                </div>
                {(x.is_external || !x.has_account || x.status !== 'active' || x.groups.length > 0 || x.sessions > 0 || !x.on_program) && (
                  <div className="mt-2 flex flex-wrap items-center gap-1.5 ps-[54px]">
                    {!x.on_program && <Badge color="gray" className="font-normal">{x.groups.length ? t('pp.trainers.viaGroup') : t('pp.trainers.viaSessions')}</Badge>}
                    {x.groups.map((g) => <Badge key={g.id} color={GROUP_TONE[g.status] ?? 'gray'} className="font-normal">{t('pp.trainers.group', { group: g.group, status: t(`pp.trainers.groupStatus.${g.status}`) })}</Badge>)}
                    {x.sessions > 0 && <Badge color="navy" className="font-normal">{t('pp.trainers.sessions', { n: fmt.number(x.sessions) })}</Badge>}
                    {x.is_external && <Badge color="blue" className="font-normal">{t('pp.trainers.external')}</Badge>}
                    {x.status !== 'active' && <Badge color="red" className="font-normal">{t('pp.trainers.inactive')}</Badge>}
                    {!x.has_account && <Badge color="amber" className="font-normal">{t('pp.trainers.noAccount')}</Badge>}
                  </div>
                )}
                {!x.has_account && <p className="mt-1.5 flex items-start gap-1.5 ps-[54px] text-[11px] leading-5 text-amber-800"><Info className="mt-0.5 size-3.5 shrink-0" />{t('pp.trainers.noAccountHint')}</p>}
              </li>
            ))}
          </Rows>
        )}
        {panel.trainers.some((x) => x.groups.length > 0) && <p className="mt-2 px-1 text-[11px] leading-5 text-slate-500">{t('pp.trainers.viaGroupHint')}</p>}
      </section>
    </div>
  )
}
