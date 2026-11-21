<script setup lang="ts">
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import CloseIcon from '@mdi/svg/svg/close.svg?raw'
import { ref, watch, nextTick } from 'vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { extractErrorMessage } from '../utils/ocs'
import { fileName } from '../utils/path'
import { useConfirmButtons } from '../composables/useConfirmButtons'
import SnapshotDiff from './SnapshotDiff.vue'

const props = defineProps<{
    open: boolean;
    filePath: string | null;
}>()

const emit = defineEmits<{
    'update:open': [value: boolean];
    rolledBack: [];
}>()

interface Snapshot {
    id: number;
    commitHash: string;
    message: string;
    status: string;
    createdAt: number;
    // Not rendered directly: GET /diff walks it server-side to show what each
    // snapshot changed relative to the one before it.
    parentSnapshotId: number | null;
}

const snapshots = ref<Snapshot[]>([])
// A binary file has no text diff, so it gets no "Show changes" button and no preview in
// the rollback confirm dialog.
const isBinaryFile = ref(false)
const loadError = ref('')
const isLoading = ref(false)

const rollbackStatus = ref<null | 'success' | 'error'>(null)
const rollbackResultMessage = ref('')

const confirmSnapshot = ref<Snapshot | null>(null)
const isRollingBack = ref(false)

// Snapshots whose "Show changes" diff is expanded. Each diff is fetched only when opened.
const expandedSnapshotIds = ref<Set<number>>(new Set())

function toggleChanges(snapshotId: number) {
	const next = new Set(expandedSnapshotIds.value)
	if (next.has(snapshotId)) {
		next.delete(snapshotId)
	} else {
		next.add(snapshotId)
	}
	expandedSnapshotIds.value = next
}

async function loadSnapshots() {
	if (!props.filePath) return
	isLoading.value = true
	loadError.value = ''
	try {
		const response = await axios.get(generateOcsUrl('apps/gitcloud/snapshots'), {
			params: { filePath: props.filePath },
		})
		snapshots.value = response.data.ocs.data.snapshots
		isBinaryFile.value = response.data.ocs.data.binary === true
	} catch (error) {
		loadError.value = extractErrorMessage(error, 'Failed to load snapshots for the selected file.')
	} finally {
		isLoading.value = false
	}
}

watch(
	() => [props.open, props.filePath],
	([isOpen], previous) => {
		if (isOpen) {
			snapshots.value = []
			isBinaryFile.value = false
			loadError.value = ''
			rollbackStatus.value = null
			rollbackResultMessage.value = ''
			confirmSnapshot.value = null
			expandedSnapshotIds.value = new Set()
			loadSnapshots()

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

function formatRelative(unixSeconds: number): string {
	const diffMs = Date.now() - unixSeconds * 1000
	const minutes = Math.floor(diffMs / 60000)
	if (minutes < 1) return 'just now'
	if (minutes < 60) return `${minutes}m ago`
	const hours = Math.floor(minutes / 60)
	if (hours < 24) return `${hours}h ago`
	const days = Math.floor(hours / 24)
	if (days < 30) return `${days}d ago`
	return `${Math.floor(days / 30)}mo ago`
}

function formatAbsolute(unixSeconds: number): string {
	return new Date(unixSeconds * 1000).toLocaleString(undefined, {
		month: 'short',
		day: 'numeric',
		year: 'numeric',
		hour: 'numeric',
		minute: '2-digit',
	})
}

function requestRollback(snapshot: Snapshot) {
	confirmSnapshot.value = snapshot
}

async function confirmRollback() {
	if (!confirmSnapshot.value || !props.filePath) return
	isRollingBack.value = true
	try {
		const response = await axios.post(generateOcsUrl('apps/gitcloud/rollback'), {
			filePath: props.filePath,
			snapshotId: confirmSnapshot.value.id,
		})
		rollbackStatus.value = 'success'
		rollbackResultMessage.value = response.data.ocs.data.message
		confirmSnapshot.value = null
		emit('rolledBack')
		await loadSnapshots()
	} catch (error) {
		rollbackStatus.value = 'error'
		rollbackResultMessage.value = extractErrorMessage(error, 'Failed to roll back the selected file.')
		confirmSnapshot.value = null
	} finally {
		isRollingBack.value = false
	}
}

function cancelRollbackConfirm() {
	confirmSnapshot.value = null
}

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
watch(confirmSnapshot, (snapshot, previous) => {
	if (snapshot === null && previous !== null && props.open) {
		nextTick(() => panelRef.value?.focus())
	}
})

function onKeydown(event: KeyboardEvent) {
	// The rollback-confirm NcDialog teleports its own markup to <body>, but it does not
	// move focus into itself - focus stays on the "Rollback to this snapshot" button
	// that opened it, i.e. inside this drawer. So its Escape keypress does bubble up to
	// here, and without this guard a single Escape dismissed the confirm dialog *and*
	// the drawer behind it. While the dialog is up, it owns the keyboard.
	if (confirmSnapshot.value !== null) return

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

const confirmButtons = useConfirmButtons({
	label: 'Rollback',
	busyLabel: 'Rolling back…',
	variant: 'error',
	busy: () => isRollingBack.value,
	onCancel: cancelRollbackConfirm,
	onConfirm: confirmRollback,
})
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

			<p v-if="rollbackStatus === 'success'" class="rollback-panel__banner rollback-panel__banner--success" role="status">
				{{ rollbackResultMessage }}
			</p>
			<p v-if="rollbackStatus === 'error'" class="rollback-panel__banner rollback-panel__banner--error" role="alert">
				{{ rollbackResultMessage }}
			</p>

			<div class="rollback-panel__body">
				<div v-if="isLoading"
					class="rollback-panel__loading"
					role="status"
					aria-label="Loading snapshot history">
					<NcLoadingIcon :size="32" />
				</div>
				<p v-else-if="loadError" class="rollback-panel__banner rollback-panel__banner--error" role="alert">
					{{ loadError }}
				</p>
				<p v-else-if="snapshots.length === 0" class="rollback-panel__empty">
					No snapshots found for this file.
				</p>
				<div v-else class="rollback-panel__timeline">
					<div v-for="(snapshot, index) in snapshots" :key="snapshot.id" class="rollback-panel__row">
						<div class="rollback-panel__rail">
							<span
								class="rollback-panel__node"
								:class="{ 'rollback-panel__node--current': index === 0 }" />
							<span v-if="index < snapshots.length - 1" class="rollback-panel__connector" />
						</div>
						<div class="rollback-panel__content">
							<div class="rollback-panel__meta-line">
								<span class="rollback-panel__message">{{ snapshot.message }}</span>
								<span
									class="rollback-panel__pill"
									:class="
										snapshot.status === 'committed'
											? 'rollback-panel__pill--success'
											: 'rollback-panel__pill--warning'
									">
									{{ snapshot.status === "committed" ? "Committed" : "Rolled back" }}
								</span>
							</div>
							<div class="rollback-panel__timestamp">
								{{ formatRelative(snapshot.createdAt) }} · {{ formatAbsolute(snapshot.createdAt) }} ·
								<span class="rollback-panel__hash">{{ snapshot.commitHash.slice(0, 7) }}</span>
							</div>
							<div class="rollback-panel__actions">
								<span v-if="index === 0" class="rollback-panel__current-label">Current version</span>
								<NcButton v-else variant="secondary" @click="requestRollback(snapshot)">
									Rollback to this snapshot
								</NcButton>
								<NcButton v-if="!isBinaryFile"
									variant="tertiary"
									:aria-expanded="expandedSnapshotIds.has(snapshot.id) ? 'true' : 'false'"
									@click="toggleChanges(snapshot.id)">
									{{ expandedSnapshotIds.has(snapshot.id) ? "Hide changes" : "Show changes" }}
								</NcButton>
							</div>
							<SnapshotDiff v-if="filePath && !isBinaryFile && expandedSnapshotIds.has(snapshot.id)"
								:file-path="filePath"
								:snapshot-id="snapshot.id"
								against="parent" />
						</div>
					</div>
				</div>
			</div>
		</div>

		<NcDialog
			:open="confirmSnapshot !== null"
			name="Rollback this file?"
			size="normal"
			:buttons="confirmButtons"
			@update:open="(value) => !value && cancelRollbackConfirm()">
			<p class="rollback-confirm__message">
				This replaces the current content of
				<strong>{{ filePath ? fileName(filePath) : "" }}</strong>
				with the snapshot "{{ confirmSnapshot?.message }}" ({{
					confirmSnapshot ? formatRelative(confirmSnapshot.createdAt) : ""
				}}). This can't be undone automatically.
			</p>
			<p v-if="!isBinaryFile" class="rollback-confirm__message">
				Changes the rollback will make:
			</p>
			<SnapshotDiff v-if="filePath && confirmSnapshot && !isBinaryFile"
				:file-path="filePath"
				:snapshot-id="confirmSnapshot.id"
				against="current" />
		</NcDialog>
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

.rollback-panel__banner {
    margin: 16px 22px 0;
    padding: 10px 14px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
}

.rollback-panel__banner--success {
    background-color: color-mix(in srgb, var(--color-success) 15%, transparent);
    color: var(--color-success-text);
}

.rollback-panel__banner--error {
    background-color: color-mix(in srgb, var(--color-error) 15%, transparent);
    color: var(--color-error-text);
}

.rollback-panel__body {
    flex: 1;
    overflow: auto;
    padding: 22px;
}

.rollback-panel__empty {
    color: var(--color-text-maxcontrast);
    font-size: 13px;
    text-align: center;
}

.rollback-panel__row {
    display: flex;
    gap: 14px;
}

.rollback-panel__rail {
    display: flex;
    flex-direction: column;
    align-items: center;
    flex: none;
}

.rollback-panel__node {
    width: 11px;
    height: 11px;
    border-radius: 50%;
    background-color: var(--color-text-maxcontrast);
    flex: none;
    margin-top: 2px;
}

.rollback-panel__node--current {
    background-color: var(--color-primary-element);
}

.rollback-panel__connector {
    width: 2px;
    flex: 1;
    min-height: 36px;
    background-color: var(--color-border);
}

.rollback-panel__content {
    flex: 1;
    padding-bottom: 22px;
}

.rollback-panel__meta-line {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 3px;
}

.rollback-panel__message {
    font-size: 13.5px;
    font-weight: 600;
}

.rollback-panel__pill {
    font-size: 11px;
    font-weight: 600;
    padding: 2px 8px;
    border-radius: 20px;
}

.rollback-panel__pill--success {
    background-color: color-mix(in srgb, var(--color-success) 15%, transparent);
    color: var(--color-success-text);
}

.rollback-panel__pill--warning {
    background-color: var(--color-warning);
    color: var(--color-warning-text);
}

.rollback-panel__timestamp {
    font-size: 12px;
    color: var(--color-text-maxcontrast);
    margin-bottom: 8px;
}

.rollback-panel__hash {
    font-family: ui-monospace, monospace;
}

.rollback-panel__actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
}

.rollback-panel__current-label {
    font-size: 12px;
    color: var(--color-text-maxcontrast);
    font-weight: 600;
}

.rollback-confirm__message {
    font-size: 13px;
    color: var(--color-text-maxcontrast);
    line-height: 1.5;
}

.rollback-confirm__message strong {
    color: var(--color-main-text);
}
</style>
