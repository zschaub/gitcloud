<script setup lang="ts">
import NcButton from '@nextcloud/vue/components/NcButton'
import CloseIcon from '@mdi/svg/svg/close.svg?raw'
import { ref, watch, nextTick } from 'vue'
import { fileName } from '../utils/path'
import FileHistoryTimeline from './FileHistoryTimeline.vue'

const props = defineProps<{
    open: boolean;
    filePath: string | null;
}>()

const emit = defineEmits<{
    'update:open': [value: boolean];
    rolledBack: [];
}>()

// Bumped on every open so the timeline remounts with fresh state (no stale banner,
// expanded diff or confirm dialog from the previous file).
const timelineKey = ref(0)
// Mirrors the timeline's rollback confirm dialog, which this drawer has to defer to.
const isConfirmOpen = ref(false)

watch(
	() => [props.open, props.filePath],
	([isOpen], previous) => {
		if (isOpen) {
			timelineKey.value++
			isConfirmOpen.value = false

			if (!previous?.[0]) {
				previouslyFocused = document.activeElement as HTMLElement | null
				nextTick(() => panelRef.value?.focus())
			}
		} else if (previous?.[0]) {
			// Focus lives inside a drawer that is about to be removed from the DOM, so
			// it has to go back to whatever opened it rather than falling to <body>.
			previouslyFocused?.focus()
			previouslyFocused = null
		}
	},
)

function close() {
	emit('update:open', false)
}

// This drawer is a hand-rolled overlay rather than an NcDialog/NcAppSidebar, so the
// dialog semantics NcDialog would otherwise provide are supplied here: without them
// Tab walked straight out of the drawer into the dashboard still covered by the
// backdrop, opening it left focus on the now-hidden "History" button, and the only
// ways out were a mouse click on the backdrop or the close button.
const panelRef = ref<HTMLElement | null>(null)
let previouslyFocused: HTMLElement | null = null

const FOCUSABLE_SELECTOR = [
	'a[href]',
	'button:not([disabled])',
	'input:not([disabled])',
	'select:not([disabled])',
	'textarea:not([disabled])',
	'[tabindex]:not([tabindex="-1"])',
].join(', ')

function focusableElements(): HTMLElement[] {
	if (!panelRef.value) return []
	return Array.from(panelRef.value.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR))
		.filter((element) => element.offsetParent !== null)
}

// The nested confirm dialog takes focus while it is open and, on closing, hands it back
// to whatever it captured - which after a rollback is a button the reloaded snapshot
// list has already replaced, leaving focus on <body>, outside this drawer. The keydown
// handler below is bound on the backdrop, so from there Escape and the focus trap both
// stop working. Pulling focus back into the panel is what keeps the drawer keyboard-
// operable for a second action.
watch(isConfirmOpen, (isOpen, wasOpen) => {
	if (!isOpen && wasOpen && props.open) {
		nextTick(() => panelRef.value?.focus())
	}
})

function onKeydown(event: KeyboardEvent) {
	// The rollback-confirm NcDialog teleports its own markup to <body>, but it does not
	// move focus into itself - focus stays on the "Rollback to this snapshot" button
	// that opened it, i.e. inside this drawer. So its Escape keypress does bubble up to
	// here, and without this guard a single Escape dismissed the confirm dialog *and*
	// the drawer behind it. While the dialog is up, it owns the keyboard.
	if (isConfirmOpen.value) return

	if (event.key === 'Escape') {
		close()
		return
	}

	if (event.key !== 'Tab') return

	const elements = focusableElements()
	if (elements.length === 0) {
		event.preventDefault()
		panelRef.value?.focus()
		return
	}

	const first = elements[0]
	const last = elements[elements.length - 1]
	const active = document.activeElement as HTMLElement | null

	if (event.shiftKey && (active === first || active === panelRef.value)) {
		event.preventDefault()
		last.focus()
	} else if (!event.shiftKey && active === last) {
		event.preventDefault()
		first.focus()
	}
}
</script>

<template>
	<!--
		The modal backdrop, not a control: the click is a click-outside convenience and
		the keydown is the drawer's Escape/focus-trap handler. The dialog it contains is
		what carries role/aria/focus management, and Escape works without this element
		ever being reached by pointer or keyboard - so there is nothing to make focusable.
	-->
	<!-- eslint-disable-next-line vuejs-accessibility/no-static-element-interactions -->
	<div v-if="open"
		class="rollback-panel__backdrop"
		@click.self="close"
		@keydown="onKeydown">
		<div
			ref="panelRef"
			class="rollback-panel"
			role="dialog"
			aria-modal="true"
			aria-labelledby="gitcloud-rollback-panel-eyebrow gitcloud-rollback-panel-filename"
			tabindex="-1">
			<div class="rollback-panel__header">
				<div>
					<div id="gitcloud-rollback-panel-eyebrow" class="rollback-panel__eyebrow">
						Snapshot history
					</div>
					<div id="gitcloud-rollback-panel-filename" class="rollback-panel__filename">
						{{ filePath ? fileName(filePath) : "" }}
					</div>
				</div>
				<NcButton variant="tertiary" aria-label="Close" @click="close">
					<template #icon>
						<span class="rollback-panel__close-icon" aria-hidden="true" v-html="CloseIcon" />
					</template>
				</NcButton>
			</div>

			<FileHistoryTimeline v-if="filePath"
				:key="timelineKey"
				:file-path="filePath"
				@rolled-back="emit('rolledBack')"
				@confirm-open-change="(value) => (isConfirmOpen = value)" />
		</div>
	</div>
</template>

<style scoped>
.rollback-panel__backdrop {
    position: fixed;
    inset: 0;
    background-color: rgba(0, 0, 0, 0.45);
    display: flex;
    justify-content: flex-end;
    z-index: 2000;
}

.rollback-panel:focus {
    outline: none;
}

.rollback-panel {
    background-color: var(--color-main-background);
    color: var(--color-main-text);
    width: 420px;
    max-width: 92vw;
    height: 100%;
    box-shadow: -20px 0 60px rgba(0, 0, 0, 0.3);
    display: flex;
    flex-direction: column;
}

.rollback-panel__header {
    padding: 18px 22px;
    border-bottom: 1px solid var(--color-border);
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 10px;
}

.rollback-panel__eyebrow {
    font-size: 12px;
    color: var(--color-text-maxcontrast);
    margin-bottom: 2px;
}

.rollback-panel__filename {
    font-size: 16px;
    font-weight: 700;
}

.rollback-panel__close-icon {
    display: flex;
    width: 16px;
    height: 16px;
}

.rollback-panel__close-icon :deep(svg) {
    width: 100%;
    height: 100%;
    fill: currentColor;
}
</style>
