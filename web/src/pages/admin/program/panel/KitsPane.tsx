import { ArrowUpLeft, Library, PackageSearch, Plus, RefreshCw, Trash2 } from 'lucide-react'
import { useMemo, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { Badge, Button } from '@/components/ui'
import { useGet } from '@/hooks/useApi'
import { api, errorMessage } from '@/lib/api'
import { matchesArabic } from '@/lib/arabic'
import { useAuth } from '@/lib/auth'
import { dialogs } from '@/lib/dialogs'
import { fmt } from '@/lib/format'
import { toast } from '@/lib/toast'
import type { KitOption, Panel, PanelKit } from './panelData'
import { Nothing, PaneHeading, RowButton, Rows, SearchBox } from './parts'

const OFFERED = 6

/**
 * The training kits the programme teaches from. An approved kit is added, a kit that has moved on is brought to its
 * latest version, and a kit is removed; a kit that carries assessment tools brings the draft of its test with it.
 */
export default function KitsPane({ panel, put, touch }: { panel: Panel; put: (p: Panel) => void; touch: () => void }) {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const pid = panel.program.id
  const manage = panel.can.manage_kits
  const en = i18n.language === 'en'
  const nm = (k: { title_ar: string; title_en: string | null }) => (en && k.title_en ? k.title_en : k.title_ar)
  const options = useGet<{ data: KitOption[] }>(manage ? '/admin/programs/kit-options' : null, { delivery_mode: panel.program.delivery_mode }, { staleTime: 60_000 })
  const [q, setQ] = useState('')
  const [busy, setBusy] = useState<string | null>(null)
  const [fresh, setFresh] = useState<string | null>(null)
  const has = useMemo(() => new Set(panel.kits.map((k) => k.id)), [panel.kits])
  // The kits made for the programme's way of delivery come first; the search reads a title however it is typed.
  const offered = useMemo(() => (options.data?.data ?? []).filter((k) => !has.has(k.id) && matchesArabic(`${k.title_ar} ${k.title_en ?? ''} ${k.code}`, q)), [options.data, has, q])

  const send = async (key: string, call: () => Promise<{ data: { data: Panel } }>, said: string) => {
    setBusy(key)
    try { put((await call()).data.data); touch(); toast(said); return true } catch (e) { toast(errorMessage(e), 'error'); return false } finally { setBusy(null) }
  }
  const add = async (k: KitOption) => {
    const tests = (k.has_pre || k.has_post)
    if (await send(k.id, () => api.post(`/admin/programs/${pid}/kits`, { kit_id: k.id }), t(tests ? 'pp.kits.addedTests' : 'pp.kits.added', { name: nm(k) }))) setFresh(k.id)
  }
  const update = (k: PanelKit) => void send(k.id, () => api.patch(`/admin/programs/${pid}/kits/${k.id}`, { version: 'latest' }), t('pp.kits.updated', { n: fmt.number(k.version) }))
  const remove = async (k: PanelKit) => {
    if (!await dialogs.confirm(t('pp.kits.confirmRemove', { name: nm(k) }))) return
    void send(k.id, () => api.delete(`/admin/programs/${pid}/kits/${k.id}`), t('pp.kits.removed', { name: nm(k) }))
  }
  const facts = (k: KitOption | PanelKit) => (
    <>
      <span className="font-mono" dir="ltr">{k.code}</span>
      {k.duration_hours > 0 && <span>{t('pp.kits.hours', { n: fmt.number(k.duration_hours) })}</span>}
      <span>{t('pp.kits.files', { n: fmt.number(k.files) })}</span>
    </>
  )
  const marks = (k: KitOption | PanelKit) => (
    <>
      {k.has_pre && <Badge color="green" className="font-normal">{t('pp.kits.pre')}</Badge>}
      {k.has_post && <Badge color="green" className="font-normal">{t('pp.kits.post')}</Badge>}
      {!k.matches && <Badge color="amber" className="font-normal">{t('pp.kits.otherMode', { mode: t(`modes.${k.delivery}`) })}</Badge>}
    </>
  )

  return (
    <div className="space-y-6">
      {manage && (
        <section>
          <PaneHeading>{t('pp.kits.find')}</PaneHeading>
          <div className="space-y-2.5">
            <SearchBox value={q} onChange={setQ} placeholder={t('pp.kits.placeholder')} clearLabel={t('pp.trainees.cancel')} busy={options.isLoading} autoFocus={window.matchMedia('(pointer: fine)').matches} />
            {options.isLoading ? <p className="px-1 text-xs text-slate-500" role="status">{t('pp.kits.loading')}</p>
              : offered.length === 0 ? (q.trim() || (options.data?.data.length ?? 0) === 0) && (
                <Nothing icon={<PackageSearch className="size-5" />} title={t('pp.kits.none')} hint={t('pp.kits.noneHint')}
                  action={can('kits.view') && <Link to="/admin/kits" className="text-xs font-bold text-navy-800 underline underline-offset-4">{t('pp.kits.studio')}</Link>} />
              ) : (
                <>
                  {!q.trim() && <p className="px-1 text-[11px] font-bold text-slate-500">{t('pp.kits.suggestions')}</p>}
                  <Rows>
                    {offered.slice(0, OFFERED).map((k) => (
                      <li key={k.id} className="flex items-center gap-3 p-3">
                        <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-navy-50 text-navy-700"><Library className="size-5" /></span>
                        <div className="min-w-0 flex-1">
                          <div className="truncate text-sm font-bold text-navy-900">{nm(k)}</div>
                          <div className="mt-0.5 flex flex-wrap gap-x-2 text-[11px] leading-5 text-slate-500">{facts(k)}</div>
                          <div className="mt-1 flex flex-wrap gap-1.5 empty:hidden">{marks(k)}</div>
                        </div>
                        <Button size="sm" variant="gold" icon={<Plus className="size-4" />} loading={busy === k.id} disabled={busy !== null} onClick={() => void add(k)}>{t('pp.kits.add')}</Button>
                      </li>
                    ))}
                  </Rows>
                </>
              )}
          </div>
        </section>
      )}

      <section>
        <PaneHeading>{t('pp.kits.list')}</PaneHeading>
        {panel.kits.length === 0 ? <Nothing icon={<Library className="size-5" />} title={t('pp.kits.empty')} hint={manage ? t('pp.kits.emptyHint') : undefined} /> : (
          <Rows>
            {panel.kits.map((k) => (
              <li key={k.id} className={k.id === fresh ? 'sheet-row-new p-3' : 'p-3'}>
                <div className="flex items-start gap-3">
                  <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-navy-900 text-gold-300"><Library className="size-5" /></span>
                  <div className="min-w-0 flex-1">
                    <div className="text-sm font-bold leading-6 text-navy-900">{nm(k)}</div>
                    <div className="mt-0.5 flex flex-wrap gap-x-2 text-[11px] leading-5 text-slate-500">{facts(k)}</div>
                    <div className="mt-1.5 flex flex-wrap items-center gap-1.5">
                      <Badge color="navy" className="font-normal">{t('pp.kits.version', { n: fmt.number(k.pinned_version ?? k.version) })}</Badge>
                      {k.behind && <Badge color="amber" className="font-normal">{t('pp.kits.behind', { n: fmt.number(k.version) })}</Badge>}
                      {marks(k)}
                    </div>
                  </div>
                  {can('kits.view') && <Link to={`/admin/kits/${k.id}`} aria-label={t('pp.kits.openKit', { name: nm(k) })} title={t('pp.kits.openKit', { name: nm(k) })} className="grid size-10 shrink-0 place-items-center rounded-full text-slate-500 transition hover:bg-navy-100/70 hover:text-navy-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gold-500"><ArrowUpLeft className="size-4 ltr:-scale-x-100" /></Link>}
                  {manage && <RowButton danger label={t('pp.kits.remove', { name: nm(k) })} busy={busy === k.id} onClick={() => void remove(k)}><Trash2 className="size-4" /></RowButton>}
                </div>
                {manage && k.behind && (
                  <div className="mt-2.5 ps-[52px]"><Button size="sm" variant="outline" icon={<RefreshCw className="size-3.5" />} disabled={busy !== null} onClick={() => update(k)}>{t('pp.kits.update', { n: fmt.number(k.version) })}</Button></div>
                )}
              </li>
            ))}
          </Rows>
        )}
      </section>
    </div>
  )
}
