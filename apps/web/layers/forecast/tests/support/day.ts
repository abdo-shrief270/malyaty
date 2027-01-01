import { vi } from 'vitest'
import { today } from '../fixtures/planned'

/** Tests of what is planned play on the day of its fixtures. Timers stay real. */
export const onPlannedDay = (): void => void vi.useFakeTimers({ toFake: ['Date'], now: new Date(`${today}T09:00:00Z`) })
