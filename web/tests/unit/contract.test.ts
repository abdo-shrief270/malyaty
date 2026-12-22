import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import Ajv2020 from 'ajv/dist/2020'
import { describe, expect, it } from 'vitest'
import { parse } from 'yaml'
import * as data from '../fixtures/data'
import { challenged, fail, signedIn } from '../support/fake-api'

// The fixtures the other tests build on, checked against the real contract: /contracts/openapi/*.yaml and
// /contracts/schemas/capabilities.schema.json. A contract change that the web app has not followed fails here.
const contracts = join(import.meta.dirname, '..', '..', '..', 'contracts')

const schemas: Record<string, unknown> = {}
for (const file of readdirSync(join(contracts, 'openapi'))) {
  const document = parse(readFileSync(join(contracts, 'openapi', file), 'utf8')) as { components?: { schemas?: Record<string, unknown> } }
  Object.assign(schemas, document.components?.schemas)
}

const ajv = new Ajv2020({ strict: false, validateFormats: false, allErrors: true })
ajv.addSchema({ $id: 'contract', components: { schemas } })
const capabilities = ajv.compile(JSON.parse(readFileSync(join(contracts, 'schemas', 'capabilities.schema.json'), 'utf8')) as object)

function errorsOf(schema: string, value: unknown): unknown {
  const validate = ajv.compile({ $ref: `contract#/components/schemas/${schema}` })
  return validate(value) ? [] : validate.errors
}

describe('fixtures follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['User', [data.user]],
    ['AuthResult', [signedIn(data.user), challenged()]],
    ['Workspace', [data.personal, data.shop]],
    ['Role', data.roles],
    ['Member', data.members],
    ['Invitation', [data.invitation]],
    ['Activity', data.activity],
    ['Device', data.devices],
    ['Module', data.modules],
    ['UiPrefs', [data.uiPrefs]],
    ['Error', [fail(422, 'module_required', { dependants: ['goals'] }).body]],
    ['ValidationError', [fail(422, 'validation_failed', { fields: { email: ['Required.'] } }).body]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })

  it.each([
    ['empty', data.emptyCapabilities],
    ['full', data.fullCapabilities],
    ['viewer', data.viewerCapabilities],
  ])('capabilities: %s', (_name, value) => {
    capabilities(value)
    expect(capabilities.errors).toBeNull()
  })

  it('would notice a field that is not in the contract', () => {
    expect(errorsOf('User', { ...data.user, nickname: 'x' })).not.toEqual([])
  })
})
