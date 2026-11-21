<script setup lang="ts">
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { ref, computed, watch } from 'vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { extractErrorMessage } from '../utils/ocs'
import { fileName } from '../utils/path'
import { useConfirmButtons } from '../composables/useConfirmButtons'
import SnapshotDiff from './SnapshotDiff.vue'

// Matches ApiController::MAX_WORKING_TREE_PREVIEW_FILES. A larger selection gets no
// change preview rather than a slow request.
const MAX_PREVIEW_FILES = 50

const props = defineProps<{
    open: boolean;
    files: string[];
    // Which of `files` are folders (rather than plain files), so the dialog's
    // title and chips can say so instead of implying every target is a file.
    folders: string[];
}>()

const emit = defineEmits<{
    'update:open': [value: boolean];
    committed: [];
}>()

const message = ref('')
const status = ref<null | 'loading' | 'success' | 'error'>(null)
const resultMessage = ref('')
const warnings = ref<string[]>([])

const pendingConfirmation = ref(false)
const pendingWarningFiles = ref<string[]>([])
const isConfirming = ref(false)

// What changed in each selected plain file since its last commit, from GET
// /working-changes: 'text' | 'binary' | 'unchanged'. Only 'text' files get a "Show
// changes" toggle; folders aren't classified at all. Each diff is fetched only when
// its toggle is first opened.
const changeKinds = ref<Record<string, string>>({})
const expandedFiles = ref<Set<string>>(new Set())
let changeRequestId = 0

async function loadChangeKinds() {
	const requestId = ++changeRequestId
	changeKinds.value = {}
	const plainFiles = props.files.filter((file) => !props.folders.includes(file))
	if (plainFiles.length === 0 || plainFiles.length > MAX_PREVIEW_FILES) {
		return
	}
	try {
		const response = await axios.get(generateOcsUrl('apps/gitcloud/working-changes'), {
			params: { files: plainFiles },
		})
		if (requestId === changeRequestId) {
			// An empty PHP array is serialised as [] rather than {}.
			const files = response.data.ocs.data.files
			changeKinds.value = Array.isArray(files) ? {} : files
		}
	} catch {
		// The preview is optional: without it the dialog simply offers no "Show changes"
		// buttons, and committing works exactly as before.
	}
}

const previewableFiles = computed(() => props.files.filter((file) => changeKinds.value[file] === 'text'))

function toggleChanges(file: string) {
	const next = new Set(expandedFiles.value)
	if (next.has(file)) {
		next.delete(file)
	} else {
		next.add(file)
	}
	expandedFiles.value = next
}

watch(
	() => props.open,
	(isOpen) => {
		if (isOpen) {
			message.value = ''
			status.value = null
			resultMessage.value = ''
			warnings.value = []
			pendingConfirmation.value = false
			pendingWarningFiles.value = []
			expandedFiles.value = new Set()
			loadChangeKinds()
		} else {
			changeRequestId++
			changeKinds.value = {}
		}
	},
)

const title = computed(() => {
	const hasFolder = props.files.some((file) => props.folders.includes(file))
	if (props.files.length > 1) {
		return hasFolder ? `Commit ${props.files.length} items` : `Commit ${props.files.length} files`
	}
	return hasFolder ? 'Commit folder' : 'Commit file'
})

const commitDisabled = computed(
	() => message.value.trim() === '' || status.value === 'loading' || status.value === 'success',
)

async function postCommit(confirmed: boolean) {
	return axios.post(generateOcsUrl('apps/gitcloud/commit'), {
		files: props.files,
		message: message.value,
		confirmed,
	})
}

async function submitCommit() {
	if (message.value.trim() === '' || status.value === 'loading') return false

	status.value = 'loading'
	try {
		const response = await postCommit(false)
		const data = response.data.ocs.data
		if (data.status === 'warning') {
			pendingWarningFiles.value = data.warnings ?? []
			pendingConfirmation.value = true
			status.value = null
			return false
		}
		status.value = 'success'
		resultMessage.value = data.message
		warnings.value = data.warnings ?? []
		emit('committed')
	} catch (error) {
		status.value = 'error'
		resultMessage.value = extractErrorMessage(error, 'Failed to commit changes to GitCloud.')
	}
	return false
}

async function confirmCommit() {
	isConfirming.value = true
	try {
		const response = await postCommit(true)
		pendingConfirmation.value = false
		status.value = 'success'
		resultMessage.value = response.data.ocs.data.message
		warnings.value = response.data.ocs.data.warnings ?? []
		emit('committed')
	} catch (error) {
		pendingConfirmation.value = false
		status.value = 'error'
		resultMessage.value = extractErrorMessage(error, 'Failed to commit changes to GitCloud.')
	} finally {
		isConfirming.value = false
	}
}

function cancelPendingConfirmation() {
	pendingConfirmation.value = false
	pendingWarningFiles.value = []
}

function close() {
	emit('update:open', false)
}

const buttons = computed(() => {
	const closeButton = {
		label: status.value === 'success' ? 'Done' : 'Cancel',
		variant: 'tertiary' as const,
		callback: () => {
			close()
		},
	}
	if (status.value === 'success') {
		return [closeButton]
	}
	return [
		closeButton,
		{
			label: status.value === 'loading' ? 'Committing…' : 'Commit',
			variant: 'primary' as const,
			disabled: commitDisabled.value,
			callback: submitCommit,
		},
	]
})

const confirmButtons = useConfirmButtons({
	label: 'Commit',
	busyLabel: 'Committing…',
	variant: 'primary',
	busy: () => isConfirming.value,
	onCancel: cancelPendingConfirmation,
	onConfirm: confirmCommit,
})
</script>

<template>
	<NcDialog
		:open="open"
		:name="title"
		size="normal"
		:buttons="buttons"
		@update:open="(value) => !value && close()">
		<div class="commit-dialog">
			<div class="commit-dialog__chips">
				<span v-for="file in files" :key="file" class="commit-dialog__chip">
					{{ fileName(file) }}{{ folders.includes(file) ? '/' : '' }}
				</span>
			</div>

			<ul v-if="previewableFiles.length > 0 && status !== 'success'" class="commit-dialog__previews">
				<li v-for="file in previewableFiles" :key="file" class="commit-dialog__preview">
					<div class="commit-dialog__preview-header">
						<span class="commit-dialog__preview-name">{{ fileName(file) }}</span>
						<NcButton variant="tertiary"
							:aria-expanded="expandedFiles.has(file) ? 'true' : 'false'"
							:aria-label="`${expandedFiles.has(file) ? 'Hide' : 'Show'} changes to ${fileName(file)}`"
							@click="toggleChanges(file)">
							{{ expandedFiles.has(file) ? "Hide changes" : "Show changes" }}
						</NcButton>
					</div>
					<SnapshotDiff v-if="expandedFiles.has(file)" :file-path="file" working-tree />
				</li>
			</ul>

			<NcTextArea
				:model-value="message"
				label="Commit message"
				placeholder="Describe what changed…"
				:rows="3"
				:disabled="status === 'loading' || status === 'success'"
				@update:model-value="message = String($event)" />

			<p v-if="status === 'success'" class="commit-dialog__result commit-dialog__result--success" role="status">
				{{ resultMessage }}
			</p>
			<p v-if="status === 'error'" class="commit-dialog__result commit-dialog__result--error" role="alert">
				{{ resultMessage }}
			</p>
			<NcNoteCard v-if="warnings.length > 0" type="warning" heading="Oversized files committed anyway">
				<ul class="commit-dialog__warnings">
					<li v-for="file in warnings" :key="file">
						{{ fileName(file) }}
					</li>
				</ul>
			</NcNoteCard>
		</div>
	</NcDialog>

	<NcDialog
		:open="pendingConfirmation"
		name="File size warning"
		size="small"
		:buttons="confirmButtons"
		@update:open="(value) => !value && cancelPendingConfirmation()">
		<p class="commit-dialog__confirm-message">
			Git may not handle this correctly due to size:
		</p>
		<ul class="commit-dialog__warnings">
			<li v-for="file in pendingWarningFiles" :key="file">
				{{ fileName(file) }}
			</li>
		</ul>
		<p class="commit-dialog__confirm-message">
			Commit anyway, or cancel and remove the oversized file(s) first.
		</p>
	</NcDialog>
</template>

<style scoped>
.commit-dialog {
    display: flex;
    flex-direction: column;
    gap: 16px;
    padding: 4px 0 12px;
}

.commit-dialog__chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.commit-dialog__chip {
    font-size: 12px;
    background-color: var(--color-background-hover);
    border: 1px solid var(--color-border);
    border-radius: 6px;
    padding: 4px 9px;
}

.commit-dialog__previews {
    display: flex;
    flex-direction: column;
    gap: 4px;
    margin: 0;
    padding: 0;
    list-style: none;
}

.commit-dialog__preview {
    min-width: 0;
}

.commit-dialog__preview-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.commit-dialog__preview-name {
    font-size: 13px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.commit-dialog__result {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
    font-weight: 600;
    margin: 0;
}

.commit-dialog__result--success {
    color: var(--color-success-text);
}

.commit-dialog__result--error {
    color: var(--color-error-text);
}

.commit-dialog__warnings {
    margin: 0;
    padding-inline-start: 18px;
}

.commit-dialog__confirm-message {
    font-size: 13px;
    line-height: 1.5;
}
</style>
