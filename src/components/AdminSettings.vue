<script setup lang="ts">
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { computed, onMounted, ref } from 'vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { loadState } from '@nextcloud/initial-state'
import { extractErrorMessage } from '../utils/ocs'
import { useConfirmButtons } from '../composables/useConfirmButtons'
import { patternsToText, textToPatterns } from '../utils/ignorePatterns'

const maxFileSizeMb = ref<number>(loadState('gitcloud', 'max-file-size-mb', 100))
const enforcementMode = ref<string>(loadState('gitcloud', 'enforcement-mode', 'block'))
const gitBinaryMode = ref<string>(loadState('gitcloud', 'git-binary-mode', 'auto'))

const status = ref<null | 'loading' | 'success' | 'error'>(null)
const resultMessage = ref('')

const ignorePatternsText = ref(patternsToText(loadState<string[]>('gitcloud', 'ignore-patterns', [])))
const ignoreStatus = ref<null | 'loading' | 'success' | 'error'>(null)
const ignoreMessage = ref('')

interface GitBinaryStatus {
	systemGitAvailable: boolean
	staticGitAvailable: boolean
	resolvedBinary: string
	architecture: string | null
	installedVersion: string | null
	pinnedVersion: string | null
	updateAvailable: boolean
}

const gitStatus = ref<GitBinaryStatus | null>(null)
const gitStatusError = ref('')
const downloadStatus = ref<null | 'loading' | 'success' | 'error'>(null)
const downloadMessage = ref('')

const checkingForUpdate = ref(false)
const hasCheckedForUpdate = ref(false)
const showUpdateConfirm = ref(false)

const updateAvailableMessage = computed(() => {
	if (!gitStatus.value) return ''
	const pinned = gitStatus.value.pinnedVersion ? ` (${gitStatus.value.pinnedVersion})` : ''
	const installed = gitStatus.value.installedVersion ? ` — you currently have ${gitStatus.value.installedVersion}` : ''
	return `A newer static git build is available${pinned}${installed}.`
})

async function loadGitStatus() {
	try {
		const response = await axios.get(generateOcsUrl('apps/gitcloud/admin/git-binary-status'))
		gitStatus.value = response.data.ocs.data
		gitStatusError.value = ''
	} catch (error) {
		// Reported rather than swallowed: every control below is v-if-gated on
		// gitStatus, so a silent failure made the whole panel vanish with no
		// explanation - indistinguishable from "this app has no such feature".
		gitStatus.value = null
		gitStatusError.value = extractErrorMessage(error, 'Failed to load the git binary status.')
	}
}

async function save() {
	status.value = 'loading'
	// Cleared so a "Downloaded static git vX" note card from earlier in this page's
	// life doesn't sit alongside the result of an unrelated settings save.
	downloadStatus.value = null
	downloadMessage.value = ''
	try {
		const response = await axios.post(generateOcsUrl('apps/gitcloud/admin/settings'), {
			maxFileSizeMb: maxFileSizeMb.value,
			enforcementMode: enforcementMode.value,
			gitBinaryMode: gitBinaryMode.value,
		})
		status.value = 'success'
		resultMessage.value = response.data.ocs.data.message
		await loadGitStatus()
	} catch (error) {
		status.value = 'error'
		resultMessage.value = extractErrorMessage(error, 'Failed to save GitCloud settings.')
	}
}

async function saveIgnorePatterns() {
	ignoreStatus.value = 'loading'
	try {
		const response = await axios.post(generateOcsUrl('apps/gitcloud/admin/ignore-patterns'), {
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

async function downloadStaticGit() {
	downloadStatus.value = 'loading'
	try {
		const response = await axios.post(generateOcsUrl('apps/gitcloud/admin/download-static-git'))
		downloadStatus.value = 'success'
		downloadMessage.value = response.data.ocs.data.message
		await loadGitStatus()
	} catch (error) {
		downloadStatus.value = 'error'
		downloadMessage.value = extractErrorMessage(error, 'Failed to download the static git binary.')
	}
}

async function checkForUpdates() {
	checkingForUpdate.value = true
	hasCheckedForUpdate.value = false
	await loadGitStatus()
	checkingForUpdate.value = false
	hasCheckedForUpdate.value = true
}

function cancelUpdateConfirm() {
	showUpdateConfirm.value = false
}

async function confirmUpdate() {
	await downloadStaticGit()
	showUpdateConfirm.value = false
}

const updateConfirmButtons = useConfirmButtons({
	label: 'Update',
	busyLabel: 'Updating…',
	variant: 'primary',
	busy: () => downloadStatus.value === 'loading',
	onCancel: cancelUpdateConfirm,
	onConfirm: confirmUpdate,
})

onMounted(loadGitStatus)
</script>

<template>
	<NcSettingsSection
		name="GitCloud"
		description="Configure the maximum file size GitCloud will commit and how oversized files are handled.">
		<NcInputField
			v-model="maxFileSizeMb"
			type="number"
			label="Maximum file size (MB)"
			:min="1" />

		<div class="admin-settings__enforcement">
			<NcCheckboxRadioSwitch
				v-model="enforcementMode"
				value="block"
				name="enforcement-mode"
				type="radio">
				Block commits containing oversized files
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch
				v-model="enforcementMode"
				value="warn"
				name="enforcement-mode"
				type="radio">
				Warn, but still commit oversized files
			</NcCheckboxRadioSwitch>
		</div>

		<NcButton variant="primary" :disabled="status === 'loading'" @click="save">
			{{ status === "loading" ? "Saving…" : "Save" }}
		</NcButton>

		<NcNoteCard v-if="status === 'success'" type="success" :text="resultMessage" />
		<NcNoteCard v-if="status === 'error'" type="error" :text="resultMessage" />

		<h3 class="admin-settings__subheading">
			Ignore patterns
		</h3>
		<p>
			Files matching these patterns are left out of the Uncommitted list and skipped
			when a folder is committed. They apply to every user, on top of each user's own
			list. A file someone selects explicitly is still committed, and files GitCloud
			already tracks stay tracked.
		</p>
		<p class="admin-settings__hint">
			One pattern per line; lines starting with # are comments. <code>*.tmp</code>
			matches a name in any folder, <code>build/*.log</code> matches from the top of
			the user's files, and a trailing <code>/</code> (<code>node_modules/</code>)
			matches a folder and everything in it.
		</p>

		<NcTextArea
			:model-value="ignorePatternsText"
			label="Ignore patterns (all users)"
			:rows="8"
			resize="vertical"
			class="admin-settings__patterns"
			:disabled="ignoreStatus === 'loading'"
			@update:model-value="ignorePatternsText = String($event)" />

		<NcButton variant="primary" :disabled="ignoreStatus === 'loading'" @click="saveIgnorePatterns">
			{{ ignoreStatus === "loading" ? "Saving…" : "Save ignore patterns" }}
		</NcButton>

		<NcNoteCard v-if="ignoreStatus === 'success'" type="success" :text="ignoreMessage" />
		<NcNoteCard v-if="ignoreStatus === 'error'" type="error" :text="ignoreMessage" />

		<h3 class="admin-settings__subheading">
			Git binary
		</h3>
		<p>
			Choose which git executable GitCloud uses: automatically prefer a bundled static
			binary when one is available, always use the system-installed git on PATH, or
			always use the bundled static binary.
		</p>

		<div class="admin-settings__enforcement">
			<NcCheckboxRadioSwitch v-model="gitBinaryMode"
				value="auto"
				name="git-binary-mode"
				type="radio">
				Automatic (prefer bundled static git, fall back to system git)
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch v-model="gitBinaryMode"
				value="system"
				name="git-binary-mode"
				type="radio">
				Always use system git
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch v-model="gitBinaryMode"
				value="static"
				name="git-binary-mode"
				type="radio">
				Always use bundled static git
			</NcCheckboxRadioSwitch>
		</div>

		<NcNoteCard v-if="gitStatusError" type="error" :text="gitStatusError" />

		<ul v-if="gitStatus" class="admin-settings__git-status">
			<li>System git: {{ gitStatus.systemGitAvailable ? 'Available' : 'Not found' }}</li>
			<li>
				Static git{{ gitStatus.architecture ? ` (${gitStatus.architecture})` : '' }}:
				{{ gitStatus.staticGitAvailable
					? `Downloaded${gitStatus.installedVersion ? ' (' + gitStatus.installedVersion + ')' : ''}`
					: 'Not downloaded' }}
			</li>
			<li>Currently in use: {{ gitStatus.resolvedBinary === 'none' ? 'None — git is unavailable' : gitStatus.resolvedBinary }}</li>
		</ul>

		<p v-if="gitStatus && gitStatus.architecture === null">
			A bundled static git binary is only available for Linux amd64/arm64 servers.
		</p>

		<NcButton
			v-if="gitStatus && gitStatus.architecture && (!gitStatus.staticGitAvailable || gitStatus.installedVersion === null)"
			:disabled="downloadStatus === 'loading'"
			@click="downloadStaticGit">
			{{ downloadStatus === "loading" ? "Downloading…" : "Download static git" }}
		</NcButton>

		<NcButton
			v-if="gitStatus && gitStatus.staticGitAvailable"
			:disabled="checkingForUpdate"
			@click="checkForUpdates">
			{{ checkingForUpdate ? "Checking…" : "Check for updates" }}
		</NcButton>

		<NcNoteCard v-if="downloadStatus === 'success'" type="success" :text="downloadMessage" />
		<NcNoteCard v-if="downloadStatus === 'error'" type="error" :text="downloadMessage" />

		<NcNoteCard
			v-if="hasCheckedForUpdate && gitStatus && !gitStatus.updateAvailable && gitStatus.installedVersion !== null"
			type="success"
			text="Static git is already up to date." />

		<NcNoteCard
			v-if="hasCheckedForUpdate && gitStatus && !gitStatus.updateAvailable && gitStatus.installedVersion === null"
			type="warning"
			text="The installed static git's version is unknown (it was installed before version tracking existed), so update checks can't tell whether it's current. Download static git again to enable update checks." />

		<template v-if="gitStatus && gitStatus.updateAvailable">
			<NcNoteCard type="warning" :text="updateAvailableMessage" />
			<NcButton variant="primary" @click="showUpdateConfirm = true">
				Update static git
			</NcButton>
		</template>

		<NcDialog
			:open="showUpdateConfirm"
			name="Update static git?"
			size="small"
			:buttons="updateConfirmButtons"
			@update:open="(value) => !value && cancelUpdateConfirm()">
			<p>
				Download and install static git {{ gitStatus?.pinnedVersion }}, replacing the
				currently installed {{ gitStatus?.installedVersion }}?
			</p>
		</NcDialog>
	</NcSettingsSection>
</template>

<style scoped>
.admin-settings__enforcement {
    display: flex;
    flex-direction: column;
    gap: 4px;
    margin: 12px 0;
}

.admin-settings__subheading {
    margin-block-start: 24px;
}

.admin-settings__hint {
    color: var(--color-text-maxcontrast);
}

.admin-settings__patterns {
    margin: 12px 0;
}

.admin-settings__patterns :deep(textarea) {
    font-family: var(--font-face-monospace, monospace);
}

.admin-settings__git-status {
    margin: 12px 0;
    padding-inline-start: 20px;
}
</style>
