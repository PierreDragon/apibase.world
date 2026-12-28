import { useState } from 'react'
import { teamDecide, type TeamList, type TeamReviewQuestion } from '../api'
import { t } from '../i18n'

interface Props {
  access: { host: string; user: string; pass: string; idToken: number; base: string }
  questions: TeamReviewQuestion[]
  onChange: (list: TeamList) => void
  onClose: () => void
}

// Shown over the NQL page, so the conversation in progress is kept.
export default function TeamReview({ access, questions, onChange, onClose }: Props) {
  const [checked, setChecked] = useState<string[]>([])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const pending  = questions.filter(q => q.status === 'pending')
  const lowered  = questions.filter(q => q.status === 'approved' && q.lowered)
  const approved = questions.filter(q => q.status === 'approved' && !q.lowered)
  const refused  = questions.filter(q => q.status === 'refused')
  // A question withdrawn meanwhile is no longer counted.
  const selected = pending.filter(q => checked.includes(q.id)).map(q => q.id)

  async function decide(ids: string[], decision: 'approve' | 'refuse') {
    if (busy || ids.length === 0) return
    setBusy(true)
    setError('')
    try {
      const res = await teamDecide(access.host, access.user, access.pass, access.idToken, access.base, ids, decision)
      if (res.ok && res.review) {
        onChange(res)
        setChecked([])
      } else {
        setError(res.error === 'TEAM_STORAGE' || !res.error ? t('team_unavailable') : res.error)
      }
    } catch {
      setError(t('server_unreachable'))
    } finally {
      setBusy(false)
    }
  }

  const toggle = (id: string) =>
    setChecked(list => (list.includes(id) ? list.filter(x => x !== id) : [...list, id]))

  return (
    <div
      role="dialog" aria-modal="true" aria-label={t('review_title')}
      className="fixed inset-0 z-40 overflow-y-auto px-4 py-6"
      style={{ background: '#0a0a0f' }}
    >
      <div className="max-w-4xl mx-auto text-sm" style={{ color: '#cbd5e1' }}>
        <div className="flex items-center justify-between mb-4">
          <h1 className="text-lg font-semibold text-white">
            {t('review_title')} · <span className="font-mono" style={{ color: '#a78bfa' }}>{access.base}</span>
          </h1>
          <Action label={t('review_close')} onClick={onClose} />
        </div>

        <p className="mb-6 px-3 py-2 rounded-lg text-xs"
          style={{ background: 'rgba(251,191,36,0.08)', color: '#fbbf24', border: '1px solid rgba(251,191,36,0.3)' }}>
          {t('review_warning')}
        </p>

        {error && <p role="alert" className="mb-4 text-xs" style={{ color: '#f87171' }}>{error}</p>}

        <Section title={t('review_pending')} count={pending.length}>
          {pending.length === 0 ? (
            <p className="text-xs" style={{ color: '#64748b' }}>{t('review_none')}</p>
          ) : (
            <>
              <div className="flex items-center gap-3 mb-3 text-xs">
                <label className="flex items-center gap-2" style={{ cursor: 'pointer' }}>
                  <input
                    type="checkbox"
                    checked={selected.length === pending.length}
                    onChange={e => setChecked(e.target.checked ? pending.map(q => q.id) : [])}
                  />
                  {t('review_all')}
                </label>
                <Action primary disabled={busy || !selected.length} onClick={() => decide(selected, 'approve')}
                  label={`${t('review_approve')} (${selected.length})`} />
                <Action disabled={busy || !selected.length} onClick={() => decide(selected, 'refuse')}
                  label={`${t('review_refuse')} (${selected.length})`} />
              </div>
              {pending.map(q => (
                <Row key={q.id} q={q}>
                  <input type="checkbox" aria-label={q.question} checked={checked.includes(q.id)} onChange={() => toggle(q.id)} />
                </Row>
              ))}
            </>
          )}
        </Section>

        {lowered.length > 0 && (
          <Section title={t('review_lowered')} count={lowered.length}>
            {lowered.map(q => (
              <Row key={q.id} q={q} after={
                <>
                  <Action disabled={busy} onClick={() => decide([q.id], 'approve')} label={t('review_keep')} />
                  <Action disabled={busy} onClick={() => decide([q.id], 'refuse')} label={t('review_remove')} />
                </>
              } />
            ))}
          </Section>
        )}

        {approved.length > 0 && (
          <Section title={t('review_approved')} count={approved.length}>
            {approved.map(q => (
              <Row key={q.id} q={q} after={
                <Action disabled={busy} onClick={() => decide([q.id], 'refuse')} label={t('review_remove')} />
              } />
            ))}
          </Section>
        )}

        {refused.length > 0 && (
          <Section title={t('review_refused')} count={refused.length}>
            {refused.map(q => (
              <Row key={q.id} q={q} after={
                <Action disabled={busy} onClick={() => decide([q.id], 'approve')} label={t('review_approve')} />
              } />
            ))}
          </Section>
        )}
      </div>
    </div>
  )
}

function Section({ title, count, children }: { title: string; count: number; children: React.ReactNode }) {
  return (
    <section className="mb-8">
      <h2 className="mb-2 text-xs font-semibold uppercase tracking-widest" style={{ color: '#64748b' }}>
        {title} ({count})
      </h2>
      {children}
    </section>
  )
}

function Row({ q, children, after }: { q: TeamReviewQuestion; children?: React.ReactNode; after?: React.ReactNode }) {
  return (
    <div className="flex items-start gap-3 mb-2 px-3 py-2 rounded-xl" style={{ background: '#12121a', border: '1px solid #1e1e2e' }}>
      {children}
      <div className="flex-1 min-w-0">
        <div className="break-words">{q.question}</div>
        <div className="text-xs" style={{ color: '#64748b' }}>
          {t('team_by')} {q.author} · {new Date(q.created * 1000).toLocaleDateString()} · {q.uses} {t('team_uses')}
          {q.lowered && <span style={{ color: '#fbbf24' }}> · {t('review_new_note')} {q.lowered.note}</span>}
        </div>
        <pre className="mt-1 text-xs font-mono whitespace-pre-wrap break-words" style={{ color: '#94a3b8' }}>{q.program}</pre>
      </div>
      {after && <div className="flex gap-2 flex-shrink-0">{after}</div>}
    </div>
  )
}

function Action({ label, onClick, disabled, primary }: {
  label: string; onClick: () => void; disabled?: boolean; primary?: boolean
}) {
  return (
    <button
      onClick={onClick}
      disabled={disabled}
      className="px-3 py-1.5 rounded-lg text-xs"
      style={{
        background: primary ? '#7c3aed' : 'none',
        color: primary ? '#fff' : '#94a3b8',
        border: `1px solid ${primary ? '#7c3aed' : '#2d2d3e'}`,
        opacity: disabled ? 0.4 : 1,
        cursor: disabled ? 'not-allowed' : 'pointer',
      }}
    >
      {label}
    </button>
  )
}
