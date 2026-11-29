import { useQueryClient } from '@tanstack/react-query'
import { useCallback } from 'react'
import { useGet } from '@/hooks/useApi'

export type PanelGroup = { id: string; code: string; title: string; status: string; capacity: number; seats_available: number; open: boolean }
export type PanelTrainer = {
  id: string; name: string; title: string | null; photo_url: string | null; organization: string | null; is_external: boolean; status: string; has_account: boolean
  on_program: boolean; role: 'lead' | 'assistant' | null; groups: { id: string; group: string; role: string; status: 'proposed' | 'approved' | 'rejected' }[]; sessions: number
}
export type PanelKit = {
  id: string; code: string; title_ar: string; title_en: string | null; delivery: string; duration_hours: number; version: number; status: string; files: number
  matches: boolean; has_pre: boolean; has_post: boolean; pinned_version: number | null; behind: boolean
}
export type KitOption = Omit<PanelKit, 'pinned_version' | 'behind'>
export type Panel = {
  program: { id: string; code: string; title: string; status: string; delivery_mode: string; start_date: string | null; end_date: string | null; total_hours: number; capacity: number; seats_taken: number }
  groups: PanelGroup[]
  counts: { trainees: number; waiting: number; trainers: number; kits: number }
  trainers: PanelTrainer[]
  kits: PanelKit[]
  can: { view_trainees: boolean; add_trainees: boolean; override_audience: boolean; manage_trainees: boolean; manage_trainers: boolean; manage_kits: boolean; open_program: boolean }
}

/** Somebody found by the trainee search, with whether they can be added to the chosen group now and, if not, why. */
export type Candidate = {
  id: string; employee_no: string; name: string | null; school: string | null; job_title: string | null; hours_last_year: number
  can_add: boolean; can_override: boolean; reason: string; message: string; failures: string[]
}

/**
 * The panel of one programme. Every change made in it answers with the panel as it is now (`put`), and tells the lists
 * behind the window — the programmes, the programme page, the registrations — to read themselves again (`touch`).
 */
export function usePanel(programId: string | null) {
  const qc = useQueryClient()
  const url = programId ? `/admin/programs/${programId}/panel` : null
  const query = useGet<{ data: Panel }>(url, undefined, { staleTime: 0 })

  const put = useCallback((panel: Panel) => {
    qc.setQueriesData<{ data: Panel }>({ predicate: (q) => q.queryKey[0] === url }, { data: panel })
  }, [qc, url])
  const touch = useCallback(() => {
    void qc.invalidateQueries({ predicate: (q) => { const key = String(q.queryKey[0] ?? ''); return key !== url && key !== '/admin/programs/kit-options' && (key.startsWith('/admin/programs') || key.startsWith('/admin/registrations') || key.startsWith('/admin/groups')) } })
  }, [qc, url])

  return { panel: query.data?.data, loading: query.isLoading, failed: query.isError, refetch: query.refetch, put, touch }
}
