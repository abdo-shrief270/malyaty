<script setup lang="ts">
import { X } from '@lucide/vue'
import type { ApiPage } from '~/types/api'
import type { Contact, ContactRole, ContactSummary } from '../types/contacts'

// A field to choose one contact, for the forms of other layers. The value holds `{ id, name }`, as records carry their
// contact, or null; send the id: `contact_id: contact?.id`.
//
//   <ContactPicker v-model="contact" :label="t('dues.form.contact')" required :error="form.fieldError('contact_id')" />
//
//   role       offers only contacts with this role (`vendor` on a vendor's bill); a new one starts with it
//   flow       whether money comes in from them or goes out to them, for what a new one most likely is
//   required   no way to leave it empty; without it the field has a clear button
//   create     offers "Add a contact" to who may add one (default on). It opens the form of a new contact and chooses
//              what was saved
//   label, hint, error, disabled, hideLabel   as on <UiInput>
//
// Typing searches the API, which reads Arabic letters and digits as people type them. Archived contacts are left out,
// except the one the record has already: the API lets a record keep that.
const model = defineModel<ContactSummary | null>({ default: null })

const props = withDefaults(
  defineProps<{
    label: string
    role?: ContactRole
    flow?: 'in' | 'out'
    hint?: string
    error?: string | null
    required?: boolean
    disabled?: boolean
    hideLabel?: boolean
    create?: boolean
  }>(),
  { role: undefined, flow: undefined, hint: undefined, error: undefined, required: false, disabled: false, hideLabel: false, create: true },
)

const { t } = useI18n()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { current: workspace } = useWorkspaces()
const describe = useApiErrorMessage()
const canView = computed(() => can('contacts.view'))
const canCreate = computed(() => props.create && can('contacts.create'))

const field = ref<HTMLElement | null>(null)
const input = ref<HTMLInputElement | null>(null)
const popup = ref<HTMLElement | null>(null)

// What came from the record, not from a choice made here: it stays on offer when it is archived.
const kept = shallowRef<ContactSummary | null>(null)
let chosen: string | null | undefined
watch(
  model,
  (contact) => {
    if ((contact?.id ?? null) !== chosen) kept.value = contact
    chosen = undefined
  },
  { immediate: true },
)
function set(contact: ContactSummary | null): void {
  if (contact?.id === model.value?.id) return
  chosen = contact?.id ?? null
  model.value = contact && { id: contact.id, name: contact.name }
}

// --- the search -----------------------------------------------------------------------------------------------------
/** What is being typed; null while the field shows the choice. */
const typed = ref<string | null>(null)
const text = computed(() => typed.value ?? model.value?.name ?? '')
const query = computed(() => (typed.value ?? '').trim())

const found = shallowRef<Contact[]>([])
/** What `found` answers; null until the first answer, and after a failure. */
const answered = ref<string | null>(null)
const more = ref(false)
const failure = ref<string | null>(null)
const searching = computed(() => answered.value !== query.value && !failure.value)
let latest = 0
let timer: number | undefined

async function search(): Promise<void> {
  window.clearTimeout(timer)
  const call = ++latest
  const wanted = query.value
  failure.value = null
  try {
    const page = await api.get<ApiPage<Contact>>('/contacts', { query: { limit: 50, filter: { search: wanted, role: props.role, is_archived: 'false' } } })
    if (call !== latest) return
    found.value = page.data
    more.value = page.meta.next_cursor !== null
    answered.value = wanted
  } catch (cause) {
    if (call !== latest) return
    found.value = []
    answered.value = null
    failure.value = describe(cause)
  }
}

/** An answer that is on its way is for nobody any more. */
function drop(): void {
  window.clearTimeout(timer)
  latest += 1
  answered.value = null
}
watch(query, () => {
  // Whatever comes now is about another text.
  drop()
  failure.value = null
  if (box.open.value) timer = window.setTimeout(() => void search(), 250)
})
onBeforeUnmount(drop)

// --- the options ----------------------------------------------------------------------------------------------------
type Option = { key: string; contact: ContactSummary | null }

const options = computed<Option[]>(() => {
  if (searching.value || failure.value) return []
  const contacts: ContactSummary[] = [...found.value]
  if (kept.value && !contacts.some((contact) => contact.id === kept.value?.id) && nameMatches(kept.value.name, query.value)) contacts.unshift(kept.value)
  const result: Option[] = contacts.map((contact) => ({ key: contact.id, contact }))
  // Two contacts can have one name, so a name that is there already does not take the offer away.
  if (canCreate.value) result.push({ key: 'new', contact: null })
  return result
})
const nothingFound = computed(() => !searching.value && !failure.value && !options.value.some((option) => option.contact))

const box = useCombobox(field, popup, {
  count: () => options.value.length,
  start: () => {
    if (!query.value) return options.value.findIndex((option) => option.key === model.value?.id)
    const exact = options.value.findIndex((option) => option.contact && nameKey(option.contact.name) === nameKey(query.value))
    return exact === -1 && options.value.length ? 0 : exact
  },
  choose: (index) => {
    const option = options.value[index]
    if (!option) return
    if (option.contact) set(option.contact)
    else openForm()
    typed.value = null
  },
})
watch(options, () => {
  if (box.open.value) box.restart()
})
watch(box.open, (isOpen) => {
  if (!isOpen) drop()
})

function show(): void {
  if (props.disabled || !canView.value || (box.open.value && !failure.value)) return
  box.show()
  // Contacts come and go on other screens and with other people: each opening asks again.
  void search()
}

function onClick(): void {
  if (!box.open.value) input.value?.select()
  show()
}

function onInput(event: Event): void {
  const before = query.value
  typed.value = (event.target as HTMLInputElement).value
  if (box.open.value) return
  box.show()
  // Another text is searched for by itself.
  if (query.value === before) void search()
}

function onKeydown(event: KeyboardEvent): void {
  if (['ArrowDown', 'ArrowUp'].includes(event.key) && !box.open.value && !event.isComposing) {
    event.preventDefault()
    show()
    return
  }
  box.onKeydown(event)
}

function onBlur(): void {
  // Emptied on purpose, and left: no contact.
  if (typed.value !== null && query.value === '' && !props.required) set(null)
  typed.value = null
  box.hide()
}

function clear(): void {
  set(null)
  typed.value = null
  input.value?.focus()
}

// --- a new contact --------------------------------------------------------------------------------------------------
const formOpen = ref(false)
// Stays once it was opened: a dialog that closes gives the focus back to this field, one that is removed does not.
const formNeeded = ref(false)
const newName = ref('')

function openForm(): void {
  newName.value = query.value
  formNeeded.value = true
  formOpen.value = true
}
</script>

<template>
  <div>
    <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="canView ? hint : t('contacts.picker.no_access')" :error="error" :required="required" :hide-label="hideLabel">
      <div ref="field" class="relative">
        <input
          :id="id"
          ref="input"
          type="text"
          role="combobox"
          autocomplete="off"
          spellcheck="false"
          aria-autocomplete="list"
          aria-haspopup="listbox"
          :maxlength="100"
          :aria-expanded="box.open.value"
          :aria-controls="box.open.value ? box.listId : undefined"
          :aria-activedescendant="box.activeId.value"
          :aria-describedby="describedBy"
          :aria-invalid="invalid || undefined"
          :aria-required="required || undefined"
          :disabled="disabled || !canView"
          :placeholder="t('contacts.picker.placeholder')"
          :value="text"
          class="min-h-11 w-full rounded-field border bg-ground ps-4 pe-12 text-start text-body text-ellipsis text-ink disabled:bg-surface disabled:text-muted"
          :class="invalid ? 'border-danger' : 'border-muted/70'"
          data-testid="contact-picker"
          @click="onClick"
          @input="onInput"
          @keydown="onKeydown"
          @blur="onBlur"
        >
        <button
          v-if="model && !required && !disabled && canView"
          type="button"
          class="absolute end-0.5 top-1/2 inline-flex size-11 -translate-y-1/2 items-center justify-center rounded-full text-muted hover:text-ink"
          :aria-label="t('contacts.picker.clear')"
          :title="t('contacts.picker.clear')"
          data-testid="contact-clear"
          @click="clear"
        >
          <UiIcon :icon="X" :size="20" />
        </button>
        <UiIcon v-else name="chevron-down" :size="20" class="pointer-events-none absolute end-3.5 top-1/2 -translate-y-1/2 text-muted" />

        <div
          v-if="box.open.value"
          ref="popup"
          popover="manual"
          class="fixed inset-auto z-50 m-0 overflow-y-auto rounded-field border border-line bg-ground p-1.5 text-ink"
          data-testid="contact-options"
          @mousedown.prevent
        >
          <div v-if="failure" class="flex flex-col items-start gap-2 px-3 py-2.5">
            <p role="alert" class="text-body text-ink">{{ failure }}</p>
            <UiButton variant="secondary" size="sm" data-testid="contact-search-again" @click="search">{{ t('states.retry') }}</UiButton>
          </div>
          <p v-else-if="searching" role="status" class="px-3 py-2.5 text-body text-muted">{{ t('states.loading') }}</p>
          <p v-else-if="nothingFound" role="status" class="px-3 py-2.5 text-body text-muted">{{ query ? t('contacts.none_match', { query: isolate(query) }) : t('contacts.empty') }}</p>
          <ul v-show="options.length" :id="box.listId" role="listbox" :aria-label="label">
            <li
              v-for="(option, index) in options"
              :id="box.optionId(index)"
              :key="option.key"
              role="option"
              :aria-selected="option.key === model?.id"
              class="flex min-h-11 cursor-pointer items-center gap-2 rounded-nav px-3 py-1.5 text-body"
              :class="[index === box.active.value ? 'bg-primary-soft text-primary-strong' : 'text-ink', option.contact ? '' : 'font-semibold text-primary']"
              :data-option="option.key"
              @mousemove="box.active.value = index"
              @click="box.choose(index)"
            >
              <template v-if="option.contact">
                <span class="min-w-0 flex-1 break-words"><bdi>{{ option.contact.name }}</bdi></span>
                <UiIcon v-if="option.key === model?.id" name="check" :size="20" />
              </template>
              <template v-else>
                <UiIcon name="plus" :size="22" />
                <span class="min-w-0 flex-1 break-words">{{ query ? t('contacts.picker.create_named', { name: isolate(query) }) : t('contacts.add') }}</span>
              </template>
            </li>
          </ul>
          <p v-if="more && !searching" class="px-3 py-2 text-caption text-muted">{{ t('contacts.picker.more') }}</p>
        </div>
      </div>
    </UiField>
    <!-- Outside the form this field is in: what is typed there is not part of it. -->
    <Teleport v-if="formNeeded" to="body">
      <ContactFormDialog v-model:open="formOpen" :name="newName" :role="role ?? usualRole(workspace?.persona, flow)" @saved="set" />
    </Teleport>
  </div>
</template>
