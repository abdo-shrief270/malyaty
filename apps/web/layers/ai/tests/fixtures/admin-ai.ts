import type { AdminAi } from '#layers/ai/app/types/ai'

// A sample month, checked against /packages/contracts/openapi/ai.yaml by contract.test.ts.
const id = (n: number): string => `01jaicst${String(n).padStart(18, '0')}`
const cents = [62, 71, 55, 80, 94, 88, 102, 79, 110, 121, 97, 130, 118, 125, 141, 136, 112, 148, 133, 157, 162, 139, 174, 155, 168, 142, 190, 181, 205, 221, 284]
const workspace = (n: number, name: string, owner: string, used: number, cost: number, limit: number | null): AdminAi['workspaces'][number] => ({
  workspace: { id: id(n), name },
  owner: { id: id(n + 10), name: owner, email: `user${n}@example.com` },
  plan: { id: id(30), key: 'free', name: 'Free' },
  calls: used * 2,
  cost_micros: cost,
  used,
  limit,
})

export const december: AdminAi = {
  settings: { is_enabled: true, monthly_limit_micros: 60_000_000, is_paused: false, paused_because: null, counted_micros: null },
  is_configured: true,
  month: '2026-12',
  total: { cost_micros: 41_800_000, calls: 6920, messages: 3460, people: 286, failed: 45, unpriced_calls: 0 },
  days: cents.map((cost, index) => ({ date: `2026-12-${String(index + 1).padStart(2, '0')}`, cost_micros: cost * 10_000, calls: cost * 2 })),
  kinds: [{ kind: 'assistant', cost_micros: 37_620_000, calls: 6200 }, { kind: 'onboarding', cost_micros: 4_180_000, calls: 720 }],
  failures: [{ reason: 'timeout', count: 31 }, { reason: 'declined', count: 9 }, { reason: 'too_long', count: 5 }],
  workspaces: [
    workspace(1, 'Omar freelance', 'Omar Hassan', 212, 3_100_000, 250),
    workspace(2, 'متجر النور', 'هاني سمير', 98, 1_420_000, 100),
    workspace(3, 'Home', 'Karim Fathy', 91, 1_180_000, 100),
    workspace(4, 'Sara design', 'Sara Nabil', 62, 710_000, null),
  ],
}

export const quiet: AdminAi = {
  ...december,
  month: '2026-11',
  total: { cost_micros: 0, calls: 0, messages: 0, people: 0, failed: 0, unpriced_calls: 0 },
  days: Array.from({ length: 30 }, (_, index) => ({ date: `2026-11-${String(index + 1).padStart(2, '0')}`, cost_micros: 0, calls: 0 })),
  kinds: [],
  failures: [],
  workspaces: [],
}
