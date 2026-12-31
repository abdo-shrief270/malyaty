import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import Ajv2020 from 'ajv/dist/2020'
import { parse } from 'yaml'

// The real contract, to check fixtures against: the schemas of every /packages/contracts/openapi/*.yaml together, and
// /packages/contracts/schemas/capabilities.schema.json. A layer's own contract test uses it the way
// tests/unit/contract.test.ts does.
const contracts = join(import.meta.dirname, '..', '..', '..', '..', 'packages', 'contracts')

const schemas: Record<string, unknown> = {}
for (const file of readdirSync(join(contracts, 'openapi'))) {
  const document = parse(readFileSync(join(contracts, 'openapi', file), 'utf8')) as { components?: { schemas?: Record<string, unknown> } }
  Object.assign(schemas, document.components?.schemas)
}

const ajv = new Ajv2020({ strict: false, validateFormats: false, allErrors: true })
ajv.addSchema({ $id: 'contract', components: { schemas } })

export const capabilities = ajv.compile(JSON.parse(readFileSync(join(contracts, 'schemas', 'capabilities.schema.json'), 'utf8')) as object)

/** What is wrong with the value by the schema `components.schemas.<name>`; empty when it follows it. */
export function errorsOf(schema: string, value: unknown): unknown {
  const validate = ajv.compile({ $ref: `contract#/components/schemas/${schema}` })
  return validate(value) ? [] : validate.errors
}
