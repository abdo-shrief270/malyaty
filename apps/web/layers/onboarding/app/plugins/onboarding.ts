import { ArrowLeft, CircleDollarSign, Pencil, Smartphone } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({ 'arrow-left': ArrowLeft, 'circle-dollar-sign': CircleDollarSign, pencil: Pencil, smartphone: Smartphone })
  registerWelcome('/app/welcome')
  const reset = useOnboardingReset()
  registerStateReset((change) => {
    if (change === 'user') reset()
  })
})
