// Registries feature layers add to, so a new module never edits a shell file (CLAUDE.md rule 5).
//
// The API decides WHAT is shown: `GET /me/capabilities` lists nav entries, widgets and quick actions by key
// (CLAUDE.md rule 6). A registry only says HOW a key looks in this client. A key the API sends that no layer
// registered is ignored, so the API can ship a feature before the web app does (docs/04, section 6); a key a layer
// registered that the API does not send is never rendered.
//
// A layer registers from a plugin of its own, `layers/<module>/app/plugins/<module>.ts` (see web/README.md):
//
//   export default defineNuxtPlugin(() => {
//     registerIcons({ 'credit-card': CreditCard })
//     registerNav({ cards: { label: 'cards.nav.cards' } })
//     registerWidgets({ card_due: defineAsyncComponent(() => import('../components/CardDueWidget.vue')) })
//     registerQuickActions({ 'card.payment': { label: 'cards.quick.payment', icon: 'credit-card', to: '/app/cards/pay' } })
//   })
import { shallowReactive, type Component } from 'vue'
import { barePath } from './navigation'

/** An icon by the name the API uses (`nav[].icon`), or the component itself. */
export type IconSource = string | Component

export interface NavDefinition {
  /** i18n key of the label. */
  label: string
  /** Overrides the icon name the API sends with the entry. */
  icon?: IconSource
  /** i18n key of a caption shown above the first entry of a group ("Company"). */
  group?: string
  /** A count beside the label (approvals waiting). Read reactively; 0, null and undefined show nothing. */
  badge?: () => number | null | undefined
}

export interface QuickActionDefinition {
  /** i18n key of the word on the tile. */
  label: string
  icon: IconSource
  /** Where the action leads, as a path without the language prefix (`/app/transactions/new?type=expense`). */
  to?: string
  /** Or what it does (opens a dialog). Called instead of navigating. */
  run?: () => void
}

/** Where a widget belongs on a home page that has a hero and that the member did not arrange. */
export interface WidgetLooks {
  /** The one number the page opens with: above the quick actions, without a card around it, unless the member moved it. */
  hero?: boolean
  /** A stat tile that belongs to the hero and stands among the others. It gets no data of its own and goes with the hero. */
  tile?: Component
  /** The smaller, the further up. Stat tiles have 10, what takes the full width 20, every other card 50. */
  place?: number
}

export interface SettingsSection {
  key: string
  /** `account` is about the signed-in user, `workspace` about the current workspace. */
  group: 'account' | 'workspace'
  /** i18n key of the label. */
  label: string
  /** Path without the language prefix, under /app/settings. */
  to: string
  /** Shown only to members who hold this permission key in capabilities. */
  permission?: string
  /** Or only while this says so. Read reactively. */
  when?: () => boolean
  /** Position inside the group; the shell's own sections use 10, 20, 30... */
  order?: number
}

const icons = shallowReactive(new Map<string, Component>())
const nav = shallowReactive(new Map<string, NavDefinition>())
const widgets = shallowReactive(new Map<string, Component>())
const widgetLooks = shallowReactive(new Map<string, WidgetLooks>())
const quickActions = shallowReactive(new Map<string, QuickActionDefinition>())
const headerActions = shallowReactive(new Map<string, Component>())
const settingsSections = shallowReactive(new Map<string, SettingsSection>())
let firstStep: string | null = null
let welcome: string | null = null
let topLine: Component | null = null

function addAll<T>(registry: Map<string, T>, entries: Record<string, T>): void {
  for (const [key, value] of Object.entries(entries)) registry.set(key, value)
}

/** Icons by name. The shell registers the Lucide icons it uses; a layer adds the ones its nav entries name. */
export function registerIcons(entries: Record<string, Component>): void {
  addAll(icons, entries)
}

export function resolveIcon(source: IconSource | null | undefined): Component | null {
  if (!source) return null
  return typeof source === 'string' ? (icons.get(source) ?? null) : source
}

/** How nav keys look. Without a definition, a key that has the i18n key `nav.<key>` is still shown. */
export function registerNav(entries: Record<string, NavDefinition>): void {
  addAll(nav, entries)
}

export function navDefinition(key: string): NavDefinition | undefined {
  return nav.get(key)
}

/**
 * Dashboard widgets by key. Each gets the props `widgetKey` and `size` and loads its own data. The layer also names it, in
 * the message `dashboard.widgets.<key>`: where the home page is arranged, that is all there is of it.
 */
export function registerWidgets(entries: Record<string, Component>): void {
  addAll(widgets, entries)
}

export function widgetComponent(key: string): Component | undefined {
  return widgets.get(key)
}

export function listWidgets(): string[] {
  return [...widgets.keys()]
}

/** For the few widgets whose place on the home page says something (see WidgetLooks). */
export function registerWidgetLooks(entries: Record<string, WidgetLooks>): void {
  addAll(widgetLooks, entries)
}

export function looksOfWidget(key: string): WidgetLooks {
  return widgetLooks.get(key) ?? {}
}

/** Quick actions by key (`transaction.expense`). */
export function registerQuickActions(entries: Record<string, QuickActionDefinition>): void {
  addAll(quickActions, entries)
}

export function quickActionDefinition(key: string): QuickActionDefinition | undefined {
  return quickActions.get(key)
}

/**
 * Small round controls (<UiIconButton>) beside the logo, on every page of the product: at the top of a phone, and of the side
 * column on a computer. There is room for one or two. Each decides by itself when there is nothing to show. Load it with
 * `defineAsyncComponent({ loader, suspensible: false })`, or every first page waits for it.
 */
export function registerHeaderActions(entries: Record<string, Component>): void {
  addAll(headerActions, entries)
}

export function listHeaderActions(): [string, Component][] {
  return [...headerActions]
}

/** Where somebody goes who has just made a workspace, as a path without the language prefix; Home when no layer has one. */
export function registerFirstStep(path: string): void {
  firstStep = path
}

export const firstStepPath = (): string => firstStep ?? '/app'

/** Where somebody without any workspace is led, as a path without the language prefix; the page that makes one when no layer has another. */
export function registerWelcome(path: string): void {
  welcome = path
}

export const NEW_WORKSPACE_PATH = '/app/workspaces/new'
export const welcomePath = (): string => welcome ?? NEW_WORKSPACE_PATH

/** What one layer shows at the top of every page under /app, under the impersonation banner. It renders nothing when it has nothing. */
export function registerTopLine(component: Component): void {
  topLine = component
}

export const topLineComponent = (): Component | null => topLine

/** Pages a layer adds under /app/settings (notification preferences, API tokens...). */
export function registerSettingsSections(sections: SettingsSection[]): void {
  for (const section of sections) settingsSections.set(section.key, section)
}

export function listSettingsSections(): SettingsSection[] {
  return [...settingsSections.values()].sort((a, b) => (a.order ?? 100) - (b.order ?? 100))
}

/**
 * True for the pages about the signed-in user (the `account` sections, and /app/settings, which opens the first of
 * them). They work without a workspace.
 */
export function isAccountPath(path: string): boolean {
  const bare = barePath(path)
  return bare === '/app/settings' || listSettingsSections().some((section) => section.group === 'account' && (bare === section.to || bare.startsWith(`${section.to}/`)))
}

/** What changed: the signed-in user (and with them the workspace), or only the workspace. */
export type StateChange = 'user' | 'workspace'

const stateResets = new Set<(change: StateChange) => void>()

/**
 * State a layer keeps outside its pages (`useState`, a variable of a module) outlives a change of workspace or
 * user. Register, once in the layer's plugin, what empties it:
 *
 *   const draft = useState<Draft | null>('cards:draft', () => null)
 *   registerStateReset(() => (draft.value = null))
 */
export function registerStateReset(reset: (change: StateChange) => void): void {
  stateResets.add(reset)
}

/** Called by the shell (useSession(), useWorkspaces()) at every change. */
export function resetLayerState(change: StateChange): void {
  for (const reset of stateResets) reset(change)
}

export interface SignOutStep {
  /** Runs while the session is still there. It is not waited for longer than a moment, and may fail. */
  before: () => Promise<unknown>
  /** Signing out did not go through: puts back what `before` took away. */
  failed?: () => void
}

const signOutSteps = new Set<SignOutStep>()
const SIGN_OUT_PATIENCE = 3000

/** What a layer has to end on this device before somebody signs out, once in its plugin. State goes with registerStateReset(). */
export function registerSignOutStep(step: SignOutStep): void {
  signOutSteps.add(step)
}

/** Called by the shell before it signs out. Never fails; the answer takes it back when signing out did. */
export async function prepareSignOut(): Promise<() => void> {
  const steps = [...signOutSteps]
  await Promise.race([
    Promise.allSettled(steps.map(async (step) => step.before())),
    new Promise((resolve) => setTimeout(resolve, SIGN_OUT_PATIENCE)),
  ])
  return () => steps.forEach((step) => step.failed?.())
}

/** For tests: forget everything that was registered. */
export function clearRegistries(): void {
  for (const registry of [icons, nav, widgets, widgetLooks, quickActions, headerActions, settingsSections]) registry.clear()
  firstStep = null
  welcome = null
  topLine = null
  stateResets.clear()
  signOutSteps.clear()
}
