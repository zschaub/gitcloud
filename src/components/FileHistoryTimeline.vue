<script setup lang="ts">
// A single file's GitCloud snapshot timeline: the list of snapshots, each one's
// "Show changes" diff, and rollback with a confirm dialog that previews the change.
// Shared by the dashboard's History drawer (RollbackPanel.vue) and the Files app's
// sidebar tab (views/FilesSidebarHistoryTab.vue), so it carries no drawer chrome of
// its own: no backdrop, dialog role, focus trap or header.
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { ref, watch } from 'vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { extractErrorMessage } from '../utils/ocs'
import { fileName } from '../utils/path'
import { useConfirmButtons } from '../composables/useConfirmButtons'
import SnapshotDiff from './SnapshotDiff.vue'
import SnapshotLabelDialog from './SnapshotLabelDialog.vue'

const props = withDefaults(defineProps<{
    // Sent to the API exactly as given: a leading slash (as the Files app's node.path
    // has) is accepted, and stripped server-side.
    filePath: string;
    emptyText?: string;
}>(), {
	emptyText: 'No snapshots found for this file.',
})

const emit = defineEmits<{
    rolledBack: [];
    // Whether one of the timeline's dialogs (rollback confirm or snapshot name) is open.
    // The History drawer needs it: while a dialog is up, the drawer's own Escape and
    // focus-trap handling must stand down.
    confirmOpenChange: [open: boolean];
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
    // The name of the commit this snapshot was recorded with, if it has one.
    label: string | null;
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

// The snapshot whose name is being edited, if any.
const labelSnapshot = ref<Snapshot | null>(null)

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
	() => props.filePath,
	() => {
		snapshots.value = []
		isBinaryFile.value = false
		loadError.value = ''
		rollbackStatus.value = null
		rollbackResultMessage.value = ''
		confirmSnapshot.value = null
		labelSnapshot.value = null
		expandedSnapshotIds.value = new Set()
		loadSnapshots()
	},
	{ immediate: true },
)

watch(
	() => confirmSnapshot.value !== null || labelSnapshot.value !== null,
	(isOpen) => emit('confirmOpenChange', isOpen),
)

async function onLabelSaved(message: string) {
	labelSnapshot.value = null
	rollbackStatus.value = 'success'
	rollbackResultMessage.value = message
	await loadSnapshots()
}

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
	<div class="file-history">
		<p v-if="rollbackStatus"
			:class="['file-history__banner', `file-history__banner--${rollbackStatus}`]"
			:role="rollbackStatus === 'error' ? 'alert' : 'status'">
			{{ rollbackResultMessage }}
		</p>

		<div class="file-history__body">
			<div v-if="isLoading"
				class="file-history__loading"
				role="status"
				aria-label="Loading snapshot history">
				<NcLoadingIcon :size="32" />
			</div>
			<p v-else-if="loadError" class="file-history__banner file-history__banner--error file-history__banner--inline" role="alert">
				{{ loadError }}
			</p>
			<p v-else-if="snapshots.length === 0" class="file-history__empty">
				{{ emptyText }}
			</p>
			<div v-else class="file-history__timeline">
				<div v-for="(snapshot, index) in snapshots" :key="snapshot.id" class="file-history__row">
					<div class="file-history__rail">
						<span
							class="file-history__node"
							:class="{ 'file-history__node--current': index === 0 }" />
						<span v-if="index < snapshots.length - 1" class="file-history__connector" />
					</div>
					<div class="file-history__content">
						<div class="file-history__meta-line">
							<span class="file-history__message">{{ snapshot.message }}</span>
							<span
								class="file-history__pill"
								:class="
									snapshot.status === 'committed'
										? 'file-history__pill--success'
										: 'file-history__pill--warning'
								">
								{{ snapshot.status === "committed" ? "Committed" : "Rolled back" }}
							</span>
							<span v-if="snapshot.label" class="file-history__label" :title="snapshot.label">
								{{ snapshot.label }}
							</span>
						</div>
						<div class="file-history__timestamp">
							{{ formatRelative(snapshot.createdAt) }} · {{ formatAbsolute(snapshot.createdAt) }} ·
							<span class="file-history__hash">{{ snapshot.commitHash.slice(0, 7) }}</span>
						</div>
						<div class="file-history__actions">
							<span v-if="index === 0" class="file-history__current-label">Current version</span>
							<NcButton v-else variant="secondary" @click="confirmSnapshot = snapshot">
								Rollback to this snapshot
							</NcButton>
							<NcButton v-if="!isBinaryFile"
								variant="tertiary"
								:aria-expanded="expandedSnapshotIds.has(snapshot.id) ? 'true' : 'false'"
								@click="toggleChanges(snapshot.id)">
								{{ expandedSnapshotIds.has(snapshot.id) ? "Hide changes" : "Show changes" }}
							</NcButton>
							<NcButton variant="tertiary"
								:aria-label="snapshot.label ? `Rename snapshot ${snapshot.label}` : `Name snapshot: ${snapshot.message}`"
								@click="labelSnapshot = snapshot">
								{{ snapshot.label ? "Rename snapshot" : "Name snapshot" }}
							</NcButton>
						</div>
						<SnapshotDiff v-if="!isBinaryFile && expandedSnapshotIds.has(snapshot.id)"
							:file-path="filePath"
							:snapshot-id="snapshot.id"
							against="parent" />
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
			<p class="file-history-confirm__message">
				This replaces the current content of
				<strong>{{ fileName(filePath) }}</strong>
				with the snapshot <template v-if="confirmSnapshot?.label">
					<strong>{{ confirmSnapshot.label }}</strong>,
				</template>"{{ confirmSnapshot?.message }}" ({{
					confirmSnapshot ? formatRelative(confirmSnapshot.createdAt) : ""
				}}). This can't be undone automatically.
			</p>
			<p v-if="!isBinaryFile" class="file-history-confirm__message">
				Changes the rollback will make:
			</p>
			<SnapshotDiff v-if="confirmSnapshot && !isBinaryFile"
				:file-path="filePath"
				:snapshot-id="confirmSnapshot.id"
				against="current" />
		</NcDialog>

		<SnapshotLabelDialog
			:snapshot="labelSnapshot"
			@close="labelSnapshot = null"
			@saved="onLabelSaved" />
	</div>
</template>

<style scoped>
/*
 * The surrounding padding is set by whoever hosts the timeline, through
 * --gitcloud-history-padding: the History drawer keeps its 22px, while the Files
 * sidebar tab already sits inside NcAppSidebarTab's own padding.
 */
.file-history {
    --file-history-padding: var(--gitcloud-history-padding, 22px);
    display: flex;
    flex-direction: column;
    flex: 1;
    min-height: 0;
    min-width: 0;
}

.file-history__banner {
    margin: 16px var(--file-history-padding) 0;
    padding: 10px 14px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
}

.file-history__banner--inline {
    margin: 0;
}

.file-history__banner--success {
    background-color: color-mix(in srgb, var(--color-success) 15%, transparent);
    color: var(--color-success-text);
}

.file-history__banner--error {
    background-color: color-mix(in srgb, var(--color-error) 15%, transparent);
    color: var(--color-error-text);
}

.file-history__body {
    flex: 1;
    overflow: auto;
    padding: var(--file-history-padding);
}

.file-history__empty {
    color: var(--color-text-maxcontrast);
    font-size: 13px;
    text-align: center;
}

.file-history__row {
    display: flex;
    gap: 14px;
}

.file-history__rail {
    display: flex;
    flex-direction: column;
    align-items: center;
    flex: none;
}

.file-history__node {
    width: 11px;
    height: 11px;
    border-radius: 50%;
    background-color: var(--color-text-maxcontrast);
    flex: none;
    margin-top: 2px;
}

.file-history__node--current {
    background-color: var(--color-primary-element);
}

.file-history__connector {
    width: 2px;
    flex: 1;
    min-height: 36px;
    background-color: var(--color-border);
}

.file-history__content {
    flex: 1;
    min-width: 0;
    padding-bottom: 22px;
}

.file-history__meta-line {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 3px;
}

.file-history__message {
    font-size: 13.5px;
    font-weight: 600;
    overflow-wrap: anywhere;
}

.file-history__pill {
    font-size: 11px;
    font-weight: 600;
    padding: 2px 8px;
    border-radius: 20px;
}

.file-history__pill--success {
    background-color: color-mix(in srgb, var(--color-success) 15%, transparent);
    color: var(--color-success-text);
}

.file-history__pill--warning {
    background-color: var(--color-warning);
    color: var(--color-warning-text);
}

.file-history__label {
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

.file-history__timestamp {
    font-size: 12px;
    color: var(--color-text-maxcontrast);
    margin-bottom: 8px;
}

.file-history__hash {
    font-family: ui-monospace, monospace;
}

.file-history__actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
}

.file-history__current-label {
    font-size: 12px;
    color: var(--color-text-maxcontrast);
    font-weight: 600;
}

.file-history-confirm__message {
    font-size: 13px;
    color: var(--color-text-maxcontrast);
    line-height: 1.5;
}

.file-history-confirm__message strong {
    color: var(--color-main-text);
}
</style>
