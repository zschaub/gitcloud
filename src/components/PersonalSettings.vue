<script setup lang="ts">
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { ref } from 'vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { loadState } from '@nextcloud/initial-state'
import { extractBlobErrorMessage, extractErrorMessage } from '../utils/ocs'
import { useConfirmButtons } from '../composables/useConfirmButtons'
import { patternsToText, textToPatterns } from '../utils/ignorePatterns'

const confirmOpen = ref(false)
const confirmationText = ref('')
const isDeleting = ref(false)
const isDownloading = ref(false)

const status = ref<null | 'success' | 'error'>(null)
const resultMessage = ref('')

const backupStatus = ref<null | 'error'>(null)
const backupErrorMessage = ref('')

const ignorePatternsText = ref(patternsToText(loadState<string[]>('gitcloud', 'ignore-patterns', [])))
const adminIgnorePatterns = loadState<string[]>('gitcloud', 'admin-ignore-patterns', [])
const ignoreStatus = ref<null | 'loading' | 'success' | 'error'>(null)
const ignoreMessage = ref('')

async function saveIgnorePatterns() {
	ignoreStatus.value = 'loading'
	try {
		const response = await axios.post(generateOcsUrl('apps/gitcloud/personal/ignore-patterns'), {
			patterns: textToPatterns(ignorePatternsText.value),
		})
		ignoreStatus.value = 'success'
		ignoreMessage.value = response.data.ocs.data.message
		ignorePatternsText.value = patternsToText(response.data.ocs.data.patterns)
	} catch (error) {
		ignoreStatus.value = 'error'
		ignoreMessage.value = extractErrorMessage(error, 'Failed to save ignore patterns.')
	}
}

async function downloadBackup() {
	isDownloading.value = true
	backupStatus.value = null
	backupErrorMessage.value = ''
	try {
		const response = await axios.get(generateOcsUrl('apps/gitcloud/history/backup'), {
			responseType: 'blob',
		})
		const url = window.URL.createObjectURL(response.data as Blob)
		const link = document.createElement('a')
		link.href = url
		link.download = `gitcloud-backup-${new Date().toISOString().slice(0, 10)}.tar.gz`
		document.body.appendChild(link)
		link.click()
		link.remove()
		window.URL.revokeObjectURL(url)
	} catch (error) {
		backupStatus.value = 'error'
		backupErrorMessage.value = await extractBlobErrorMessage(error, 'Failed to download backup.')
	} finally {
		isDownloading.value = false
	}
}

function openConfirm() {
	confirmationText.value = ''
	status.value = null
	resultMessage.value = ''
	confirmOpen.value = true
}

function closeConfirm() {
	confirmOpen.value = false
}

async function confirmDelete() {
	if (confirmationText.value !== 'delete') return
	isDeleting.value = true
	try {
		const response = await axios.post(generateOcsUrl('apps/gitcloud/history/delete'))
		status.value = 'success'
		resultMessage.value = response.data.ocs.data.message
		confirmOpen.value = false
	} catch (error) {
		status.value = 'error'
		resultMessage.value = extractErrorMessage(error, 'Failed to delete commit history.')
		confirmOpen.value = false
	} finally {
		isDeleting.value = false
	}
}

const confirmButtons = useConfirmButtons({
	label: 'Permanently delete',
	busyLabel: 'Deleting…',
	variant: 'error',
	busy: () => isDeleting.value,
	disabled: () => confirmationText.value !== 'delete',
	onCancel: closeConfirm,
	onConfirm: confirmDelete,
})
</script>

<template>
	<NcSettingsSection
		name="Back up commit history"
		description="Download a backup of your GitCloud commit history. This does not include your files themselves - only the Git repository used for commits and rollbacks.">
		<NcButton :disabled="isDownloading" @click="downloadBackup">
			{{ isDownloading ? 'Preparing backup…' : 'Download backup' }}
		</NcButton>

		<NcNoteCard v-if="backupStatus === 'error'" type="error" :text="backupErrorMessage" />
	</NcSettingsSection>

	<NcSettingsSection
		name="Ignore patterns"
		description="Files matching these patterns are left out of the Uncommitted list and skipped when you commit a folder. A file you select yourself is still committed, and files GitCloud already tracks stay tracked.">
		<p class="personal-settings__hint">
			One pattern per line; lines starting with # are comments. <code>*.tmp</code>
			matches a name in any folder, <code>Drafts/*.md</code> matches from the top of
			your files, and a trailing <code>/</code> (<code>node_modules/</code>) matches a
			folder and everything in it.
		</p>

		<NcTextArea
			:model-value="ignorePatternsText"
			label="Your ignore patterns"
			:rows="6"
			resize="vertical"
			class="personal-settings__patterns"
			:disabled="ignoreStatus === 'loading'"
			@update:model-value="ignorePatternsText = String($event)" />

		<NcButton variant="primary" :disabled="ignoreStatus === 'loading'" @click="saveIgnorePatterns">
			{{ ignoreStatus === 'loading' ? 'Saving…' : 'Save ignore patterns' }}
		</NcButton>

		<NcNoteCard v-if="ignoreStatus === 'success'" type="success" :text="ignoreMessage" />
		<NcNoteCard v-if="ignoreStatus === 'error'" type="error" :text="ignoreMessage" />

		<template v-if="adminIgnorePatterns.length > 0">
			<h3 class="personal-settings__subheading">
				Also applied, set by your administrator
			</h3>
			<ul class="personal-settings__admin-patterns">
				<li v-for="pattern in adminIgnorePatterns" :key="pattern">
					<code>{{ pattern }}</code>
				</li>
			</ul>
		</template>
	</NcSettingsSection>

	<NcSettingsSection
		name="Danger zone"
		description="Permanently delete your GitCloud commit history to reclaim disk space. Your files are not affected.">
		<NcButton variant="error" @click="openConfirm">
			Delete all commit history
		</NcButton>

		<NcNoteCard v-if="status === 'success'" type="success" :text="resultMessage" />
		<NcNoteCard v-if="status === 'error'" type="error" :text="resultMessage" />

		<NcDialog
			:open="confirmOpen"
			name="Delete all commit history?"
			size="small"
			:buttons="confirmButtons"
			@update:open="(value) => !value && closeConfirm()">
			<p class="personal-settings__warning">
				This permanently deletes your entire GitCloud commit and rollback history. Your
				current files are not affected, but you will no longer be able to roll back to any
				previous snapshot. <strong>This cannot be undone.</strong>
			</p>
			<NcTextField
				v-model="confirmationText"
				label="Type &quot;delete&quot; to confirm"
				placeholder="delete" />
		</NcDialog>
	</NcSettingsSection>
</template>

<style scoped>
.personal-settings__hint {
    color: var(--color-text-maxcontrast);
}

.personal-settings__patterns {
    margin: 12px 0;
}

.personal-settings__patterns :deep(textarea) {
    font-family: var(--font-face-monospace, monospace);
}

.personal-settings__subheading {
    margin-block-start: 24px;
}

.personal-settings__admin-patterns {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 12px;
    margin: 8px 0;
}

.personal-settings__warning {
    font-size: 13px;
    line-height: 1.5;
    margin-bottom: 12px;
}
</style>
