// ESLint through @nuxt/eslint: Nuxt's own rules for Vue and TypeScript, aware of auto-imports. Correctness rules
// only; formatting is left to the editor.
import withNuxt from './.nuxt/eslint.config.mjs'

export default withNuxt({
  ignores: ['playwright-report/**', 'test-results/**'],
})
