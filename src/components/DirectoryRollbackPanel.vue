<script setup lang="ts">
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import CloseIcon from '@mdi/svg/svg/close.svg?raw'
import { computed, ref, watch, nextTick } from 'vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { extractErrorMessage } from '../utils/ocs'
import { fileName } from '../utils/path'
import { useConfirmButtons } from '../composables/useConfirmButtons'
import SnapshotDiff from './SnapshotDiff.vue'
import SnapshotLabelDialog from './SnapshotLabelDialog.vue'

/**
 * Folder rollback drawer: a merged, newest-first timeline of every snapshot of every file
 * in a folder (subfolders included, except at the repository root). Picking an entry
 * restores the whole folder to how it looked right after that snapshot, as one commit.
 * Files added later are left alone and nothing is deleted.
 *
 * The drawer mirrors RollbackPanel's hand-rolled dialog semantics (role, aria-modal,
 * focus trap, Escape, focus restore) - see the comments there for why each is needed.
 */
const props = defineProps<{
    open: boolean;
    directory: string | null;
}>()

const emit = defineEmits<{
    'update:open': [value: boolean];
    rolledBack: [];
}>()

interface DirectorySnapshot {
    id: number;
    filePath: string;
    commitHash: string;
    message: string;
    status: string;
    createdAt: number;
    parentSnapshotId: number | null;
    // The name of the commit this snapshot was recorded with, if it has one.
    label: string | null;
}

const snapshots = ref<DirectorySnapshot[]>([])
const loadError = ref('')
const isLoading = ref(false)

const rollbackStatus = ref<null | 'success' | 'error'>(null)
const rollbackResultMessage = ref('')

const confirmSnapshot = ref<DirectorySnapshot | null>(null)
const isRollingBack = ref(false)

// The snapshot whose name is being edited, if any.
const labelSnapshot = ref<DirectorySnapshot | null>(null)

const directoryLabel = computed(() => {
	if (!props.directory || props.directory === '/') return 'Root folder'
	return props.directory
})

async function loadSnapshots() {
	if (!props.directory) return
	isLoading.value = true
	loadError.value = ''
	try {
		const response = await axios.get(generateOcsUrl('apps/gitcloud/directory-snapshots'), {
			params: { directory: props.directory },
		})
		snapshots.value = response.data.ocs.data.snapshots
	} catch (error) {
		loadError.value = extractErrorMessage(error, 'Failed to load the snapshot history for this folder.')
	} finally {
		isLoading.value = false
	}
}

watch(
	() => [props.open, props.directory],
	([isOpen], previous) => {
		if (isOpen) {
			snapshots.value = []
			loadError.value = ''
			rollbackStatus.value = null
			rollbackResultMessage.value = ''
			confirmSnapshot.value = null
			labelSnapshot.value = null
			loadSnapshots()

			if (!previous?.[0]) {
				previouslyFocused = document.activeElement as HTMLElement | null
				nextTick(() => panelRef.value?.focus())
			}
		} else if (previous?.[0]) {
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

function statusLabel(status: string): string {
	if (status === 'committed') return 'Committed'
	if (status === 'deleted') return 'Deleted'
	return 'Rolled back'
}

function statusPillClass(status: string): string {
	if (status === 'committed') return 'rollback-panel__pill--success'
	if (status === 'deleted') return 'rollback-panel__pill--error'
	return 'rollback-panel__pill--warning'
}

function requestRollback(snapshot: DirectorySnapshot) {
	confirmSnapshot.value = snapshot
}

async function confirmRollback() {
	if (!confirmSnapshot.value || !props.directory) return
	isRollingBack.value = true
	try {
		const response = await axios.post(generateOcsUrl('apps/gitcloud/rollback-directory'), {
			directory: props.directory,
			snapshotId: confirmSnapshot.value.id,
		})
		rollbackStatus.value = 'success'
		rollbackResultMessage.value = response.data.ocs.data.message
		confirmSnapshot.value = null
		emit('rolledBack')
		await loadSnapshots()
	} catch (error) {
		rollbackStatus.value = 'error'
		rollbackResultMessage.value = extractErrorMessage(error, 'Failed to roll back this folder.')
		confirmSnapshot.value = null
	} finally {
		isRollingBack.value = false
	}
}

function cancelRollbackConfirm() {
	confirmSnapshot.value = null
}

async function onLabelSaved(message: string) {
	labelSnapshot.value = null
	rollbackStatus.value = 'success'
	rollbackResultMessage.value = message
	await loadSnapshots()
}

function close() {
	emit('update:open', false)
}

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

const isDialogOpen = computed(() => confirmSnapshot.value !== null || labelSnapshot.value !== null)

// After a dialog closes, focus would otherwise fall to <body>, outside the backdrop this
// drawer's keydown handler is bound to (see RollbackPanel).
watch(isDialogOpen, (isOpen, wasOpen) => {
	if (!isOpen && wasOpen && props.open) {
		nextTick(() => panelRef.value?.focus())
	}
})

function onKeydown(event: KeyboardEvent) {
	// While a dialog is up, it owns the keyboard (see RollbackPanel).
	if (isDialogOpen.value) return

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
	label: 'Roll back folder',
	busyLabel: 'Rolling back…',
	variant: 'error',
	busy: () => isRollingBack.value,
	onCancel: cancelRollbackConfirm,
	onConfirm: confirmRollback,
})
</script>

<template>
	<!-- The modal backdrop, not a control - see RollbackPanel. -->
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
			aria-labelledby="gitcloud-directory-rollback-eyebrow gitcloud-directory-rollback-name"
			tabindex="-1">
			<div class="rollback-panel__header">
				<div>
					<div id="gitcloud-directory-rollback-eyebrow" class="rollback-panel__eyebrow">
						Roll back folder
					</div>
					<div id="gitcloud-directory-rollback-name" class="rollback-panel__filename">
						{{ directoryLabel }}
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
				<p class="rollback-panel__intro">
					Pick a moment to restore every file in this folder{{ directory === "/" ? "" : " and its subfolders" }}
					to how it looked right after it. Files added later are kept.
				</p>
				<div v-if="isLoading"
					class="rollback-panel__loading"
					role="status"
					aria-label="Loading folder history">
					<NcLoadingIcon :size="32" />
				</div>
				<p v-else-if="loadError" class="rollback-panel__banner rollback-panel__banner--error" role="alert">
					{{ loadError }}
				</p>
				<p v-else-if="snapshots.length === 0" class="rollback-panel__empty">
					No snapshots found for this folder.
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
							<div class="rollback-panel__file" :title="snapshot.filePath">
								{{ fileName(snapshot.filePath) }}
							</div>
							<div class="rollback-panel__meta-line">
								<span class="rollback-panel__message">{{ snapshot.message }}</span>
								<span class="rollback-panel__pill" :class="statusPillClass(snapshot.status)">
									{{ statusLabel(snapshot.status) }}
								</span>
								<span v-if="snapshot.label" class="rollback-panel__label" :title="snapshot.label">
									{{ snapshot.label }}
								</span>
							</div>
							<div class="rollback-panel__timestamp">
								{{ formatRelative(snapshot.createdAt) }} · {{ formatAbsolute(snapshot.createdAt) }} ·
								<span class="rollback-panel__hash">{{ snapshot.commitHash.slice(0, 7) }}</span>
							</div>
							<div class="rollback-panel__actions">
								<span v-if="index === 0" class="rollback-panel__current-label">Current state</span>
								<NcButton v-else
									variant="secondary"
									:aria-label="`Restore folder to this point: ${snapshot.message}, ${formatAbsolute(snapshot.createdAt)}`"
									@click="requestRollback(snapshot)">
									Restore folder to this point
								</NcButton>
								<NcButton variant="tertiary"
									:aria-label="snapshot.label ? `Rename snapshot ${snapshot.label}` : `Name snapshot: ${snapshot.message}`"
									@click="labelSnapshot = snapshot">
									{{ snapshot.label ? "Rename snapshot" : "Name snapshot" }}
								</NcButton>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>

		<NcDialog
			:open="confirmSnapshot !== null"
			name="Roll back this folder?"
			size="normal"
			:buttons="confirmButtons"
			@update:open="(value) => !value && cancelRollbackConfirm()">
			<p class="rollback-confirm__message">
				This restores every file in <strong>{{ directoryLabel }}</strong>
				to how it looked right after <template v-if="confirmSnapshot?.label">
					<strong>{{ confirmSnapshot.label }}</strong>,
				</template>"{{ confirmSnapshot?.message }}" ({{
					confirmSnapshot ? formatAbsolute(confirmSnapshot.createdAt) : ""
				}}). Files added after that are kept, nothing is deleted, and files renamed
				since then are skipped. Uncommitted edits to the restored files are lost.
			</p>
			<p class="rollback-confirm__message">
				Changes the rollback will make:
			</p>
			<SnapshotDiff v-if="directory && confirmSnapshot"
				:directory="directory"
				:snapshot-id="confirmSnapshot.id" />
		</NcDialog>

		<SnapshotLabelDialog
			:snapshot="labelSnapshot"
			@close="labelSnapshot = null"
			@saved="onLabelSaved" />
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

.rollback-panel__intro {
    font-size: 13px;
    color: var(--color-text-maxcontrast);
    line-height: 1.5;
    margin: 0 0 18px;
}

.rollback-panel__file {
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-maxcontrast);
    margin-bottom: 2px;
    overflow-wrap: anywhere;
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

.rollback-panel__pill--error {
    background-color: color-mix(in srgb, var(--color-error) 15%, transparent);
    color: var(--color-error-text);
}

.rollback-panel__pill--warning {
    background-color: var(--color-warning);
    color: var(--color-warning-text);
}

.rollback-panel__label {
    font-size: 11px;
    font-weight: 600;
    padding: 2px 8px;
    border-radius: 20px;
    background-color: var(--color-primary-element-light);
    color: var(--color-primary-element-light-text);
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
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
