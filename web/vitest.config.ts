import { defineVitestProject } from '@nuxt/test-utils/config'
import { defineConfig } from 'vitest/config'

// Two kinds of tests (pnpm test runs both), in the app and in every layer:
//   *.test.ts        plain Vitest in Node: pure functions, files, data
//   *.nuxt.test.ts   inside a Nuxt runtime (auto-imports, i18n, components) with @nuxt/test-utils
export default defineConfig({
  test: {
    projects: [
      {
        test: {
          name: 'unit',
          environment: 'node',
          include: ['tests/unit/**/*.test.ts', 'layers/*/tests/**/*.test.ts'],
          exclude: ['**/*.nuxt.test.ts'],
        },
      },
      await defineVitestProject({
        test: {
          name: 'nuxt',
          environment: 'nuxt',
          include: ['tests/**/*.nuxt.test.ts', 'layers/*/tests/**/*.nuxt.test.ts'],
        },
      }),
    ],
  },
})
