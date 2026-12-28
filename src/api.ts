const RELAY = '/api'

export interface TokenInfo {
  id_token: number
  label: string
  rqt: number
  bases: string[]
}

export interface AuthResult {
  ok: boolean
  id_user?: number
  username?: string
  lang?: string
  tokens?: TokenInfo[]
  error?: string
}

export type NQLContext = Record<string, unknown> | null

export interface NQLToolCall {
  tool: string
  input: Record<string, unknown>
}

export interface NQLChange {
  T: number
  table: string
  // Present only when the write targets another base than the current one.
  base?: string
  added: number
  modified: number
  removed: number
}

export interface NQLPending {
  program: string
  token: string
  changes: NQLChange[]
  expires: number
}

export interface NQLProgram {
  program: string
  // 'advice': a program suggested by the memory advisor (by = its display name).
  status: 'success' | 'announce' | 'error' | 'advice'
  executed?: number
  code?: string
  message?: string
  by?: string
}

// A displayed exchange sent back so the AI understands follow-ups (APIBASE 5.6).
export interface NQLHistoryEntry {
  role: 'user' | 'assistant'
  content: string
}

// A memory example shown to the AI (APIBASE 5.6).
export interface NQLMemory {
  question: string
  note: number
  same: boolean
  by?: string
}

export interface NQLConfirm {
  program: string
  token: string
}

// Mode sent per call. Omitted: the installation setting (configs.nqlmode) applies.
export type NQLMode = 'loboc' | 'tools'

// What became of the question in "Questions de l'équipe" after a rating.
export interface TeamOutcome {
  status:
    | 'pending' | 'approved' | 'refused'
    | 'not_replayable' | 'unsupported' | 'full' | 'failed'
    | 'withdrawn' | 'lowered'
  reason?: string
}

export interface TeamQuestion {
  id: string
  question: string
  author: string
  uses: number
}

// Seen by the owner of the base only.
export interface TeamReviewQuestion extends TeamQuestion {
  program: string
  status: 'pending' | 'approved' | 'refused'
  created: number
  decided: number | null
  decided_by: string | null
  last_used: number | null
  lowered: { note: number; at: number } | null
}

export interface TeamList {
  ok: boolean
  // false: the APIBASE of this host is too old for team questions.
  supported?: boolean
  owner?: boolean
  questions?: TeamQuestion[]
  review?: TeamReviewQuestion[]
  error?: string
}

export interface NQLResult {
  ok: boolean
  // Mode actually used for this answer; the display is based on it.
  mode?: NQLMode
  answer?: string
  // tools mode
  tools?: NQLToolCall[]
  plan?: NQLToolCall[]
  context?: NQLContext
  // LOBOC mode
  programs?: NQLProgram[]
  pending?: NQLPending | null
  // NQL memory: rating token (24 h) and examples shown to the AI
  feedback?: string | null
  memory?: NQLMemory[]
  // LOBOC confirmation; 'noted' answers a rating
  status?: 'success' | 'announce' | 'error' | 'noted'
  note?: number
  code?: string
  message?: string
  changes?: NQLChange[]
  // Replay: RQT used
  credits?: number
  team?: TeamOutcome
  error?: string
}

// Proof of a recent access check, valid 10 minutes, so that reading the list does not
// sign in to APIBASE each time. Kept in memory only; the password is asked for again after.
let teamTicket: string | null = null

export async function authenticate(
  host: string,
  username: string,
  password: string,
): Promise<AuthResult> {
  const res = await fetch(`${RELAY}/connect.php`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ host, username, password }),
  })

  return res.json()
}

export async function nqlQuery(
  host: string,
  username: string,
  password: string,
  idToken: number,
  base: string,
  prompt: string,
  options: {
    context?: NQLContext
    confirm?: NQLConfirm | null
    mode?: NQLMode | null
    feedback?: { token: string; note: number } | null
    history?: NQLHistoryEntry[] | null
    replay?: { program: string } | null
  } = {},
): Promise<NQLResult> {
  const { context = null, confirm = null, mode = null, feedback = null, history = null, replay = null } = options
  const payload: Record<string, unknown> = {
    host,
    username,
    password,
    id_token: idToken,
    base,
    prompt,
  }

  if (context) {
    payload.context = context
  }

  if (confirm) {
    // Sent back exactly as received: the token is signed and bound to the program.
    payload.confirm = { program: confirm.program, token: confirm.token }
  }

  if (mode) {
    payload.mode = mode
  }

  if (feedback) {
    payload.feedback = { token: feedback.token, note: feedback.note }
    if (teamTicket) payload.ticket = teamTicket
  }

  if (replay) {
    payload.replay = { program: replay.program }
  }

  if (history && history.length > 0) {
    payload.history = history
  }

  const res = await fetch(`${RELAY}/nql.php`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  })

  const data: NQLResult = await res.json()

  if (data.tools && !data.plan) {
    data.plan = data.tools
  }

  if (data.plan && !data.tools) {
    data.tools = data.plan
  }

  return data
}

export function nqlConfirm(
  host: string,
  username: string,
  password: string,
  idToken: number,
  base: string,
  pending: NQLPending,
): Promise<NQLResult> {
  // prompt is required by api_run but unused for a confirmation (no Claude call).
  // A call with confirm is always a LOBOC confirmation; mode is sent for consistency only.
  return nqlQuery(host, username, password, idToken, base, 'confirm', {
    confirm: { program: pending.program, token: pending.token },
    mode: 'loboc',
  })
}

export async function pushToDisplay(sid: string, payload: unknown): Promise<void> {
  await fetch(`${RELAY}/push.php`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ sid, payload }),
  })
}

// Opens a Plasma session (screen + phone, 12 h). The server draws its secret number.
export async function openPlasmaSession(
  host: string,
  username: string,
  password: string,
  idToken: number,
  base: string,
): Promise<string> {
  const res = await fetch(`${RELAY}/session.php`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ host, username, password, id_token: idToken, base }),
  })
  const data: { ok: boolean; sid?: string; error?: string } = await res.json()

  if (!data.ok || !data.sid) {
    throw new Error(data.error ?? 'session')
  }

  return data.sid
}

// The Plasma number travels after "#": the browser never sends that part to a server,
// so it stays out of the logs.
export function readPlasmaSid(hash: string): string {
  return new URLSearchParams(hash.replace(/^#/, '')).get('sid') ?? ''
}

export async function pollDisplay(sid: string): Promise<unknown> {
  const res = await fetch(`${RELAY}/poll.php`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ sid }),
  })

  if (!res.ok) {
    return null
  }

  return res.json()
}
export function nqlFeedback(
  host: string,
  username: string,
  password: string,
  idToken: number,
  base: string,
  token: string,
  note: number,
): Promise<NQLResult> {
  // Rates an answer for NQL memory: no Claude call, no credit. prompt is required but unused.
  return nqlQuery(host, username, password, idToken, base, 'note', { feedback: { token, note } })
}

async function teamCall<T>(
  action: 'list' | 'decide' | 'replay',
  host: string,
  username: string,
  password: string,
  idToken: number,
  base: string,
  extra: Record<string, unknown> = {},
): Promise<T> {
  const res = await fetch(`${RELAY}/team.php`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action, host, username, password, id_token: idToken, base, ticket: teamTicket, ...extra }),
  })
  const data = await res.json()
  if (typeof data.ticket === 'string') teamTicket = data.ticket
  return data
}

export function teamList(host: string, username: string, password: string, idToken: number, base: string) {
  return teamCall<TeamList>('list', host, username, password, idToken, base)
}

// Owner only. Answers with the updated list.
export function teamDecide(
  host: string, username: string, password: string, idToken: number, base: string,
  ids: string[], decision: 'approve' | 'refuse',
) {
  return teamCall<TeamList>('decide', host, username, password, idToken, base, { ids, decision })
}

// The program is taken from the server's list: only the question's number is sent.
export function teamReplay(
  host: string, username: string, password: string, idToken: number, base: string, id: string,
) {
  return teamCall<NQLResult>('replay', host, username, password, idToken, base, { id })
}
