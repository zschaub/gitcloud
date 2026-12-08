<script setup lang="ts">
// Names, renames or un-names the commit behind a snapshot. Shared by the file history
// timeline (History drawer and Files sidebar tab) and the folder rollback drawer. A
// label names the whole commit, so every file's snapshot from that commit shows it;
// the host reloads its list on `saved` to pick that up.
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, nextTick, ref, watch } from 'vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { extractErrorMessage } from '../utils/ocs'
import { useConfirmButtons } from '../composables/useConfirmButtons'

interface LabelTarget {
    id: number;
    message: string;
    label: string | null;
}

/** The longest label the server accepts (VcsService::MAX_LABEL_LENGTH). */
const MAX_LABEL_LENGTH = 100

const props = defineProps<{
    // The snapshot being named; the dialog is open while this is set.
    snapshot: LabelTarget | null;
}>()

const emit = defineEmits<{
    close: [];
    saved: [message: string];
}>()

const labelText = ref('')
const errorMessage = ref('')
const busy = ref<null | 'save' | 'remove'>(null)
const textField = ref<InstanceType<typeof NcTextField> | null>(null)

watch(
	() => props.snapshot,
	(snapshot) => {
		labelText.value = snapshot?.label ?? ''
		errorMessage.value = ''
		busy.value = null
		// NcDialog doesn't move focus into itself (see RollbackPanel), so the field
		// takes it, with any existing name selected for a quick rename.
		if (snapshot) {
			nextTick(() => {
				textField.value?.focus()
				textField.value?.select()
			})
		}
	},
	{ immediate: true },
)

const trimmedLabel = computed(() => labelText.value.trim())
const isRename = computed(() => props.snapshot?.label != null)

async function save() {
	if (!props.snapshot || trimmedLabel.value === '' || busy.value !== null) return
	busy.value = 'save'
	errorMessage.value = ''
	try {
		const response = await axios.post(generateOcsUrl('apps/gitcloud/snapshot-label'), {
			snapshotId: props.snapshot.id,
			label: trimmedLabel.value,
		})
		emit('saved', response.data.ocs.data.message)
	} catch (error) {
		errorMessage.value = extractErrorMessage(error, 'Failed to name this snapshot.')
	} finally {
		busy.value = null
	}
}

async function remove() {
	if (!props.snapshot || busy.value !== null) return
	busy.value = 'remove'
	errorMessage.value = ''
	try {
		const response = await axios.post(generateOcsUrl('apps/gitcloud/snapshot-label/delete'), {
			snapshotId: props.snapshot.id,
		})
		emit('saved', response.data.ocs.data.message)
	} catch (error) {
		errorMessage.value = extractErrorMessage(error, 'Failed to remove the label.')
	} finally {
		busy.value = null
	}
}

const saveButtons = useConfirmButtons({
	label: 'Save',
	busyLabel: 'Saving…',
	variant: 'primary',
	busy: () => busy.value === 'save',
	disabled: () => trimmedLabel.value === '' || busy.value === 'remove',
	onCancel: () => emit('close'),
	onConfirm: save,
})

const buttons = computed(() => {
	if (!isRename.value) return saveButtons.value
	const [cancel, confirm] = saveButtons.value
	return [
		cancel,
		{
			label: busy.value === 'remove' ? 'Removing…' : 'Remove label',
			variant: 'error' as const,
			disabled: busy.value !== null,
			// `false` keeps NcDialog open; `saved` makes the host close it (see useConfirmButtons).
			callback: async () => {
				await remove()
				return false
			},
		},
		confirm,
	]
})
</script>

<template>
	<NcDialog
		:open="snapshot !== null"
		:name="isRename ? 'Rename this snapshot' : 'Name this snapshot'"
		size="small"
		:buttons="buttons"
		@update:open="(value) => !value && emit('close')">
		<form class="snapshot-label" @submit.prevent="save">
			<p class="snapshot-label__hint">
				The name applies to the whole commit, so every file saved in it shows the
				label. It's kept as a Git tag, including in downloads with history.
			</p>
			<NcTextField
				ref="textField"
				v-model="labelText"
				label="Name"
				placeholder="e.g. v1 final"
				:maxlength="MAX_LABEL_LENGTH" />
			<p v-if="errorMessage" class="snapshot-label__error" role="alert">
				{{ errorMessage }}
			</p>
		</form>
	</NcDialog>
</template>

<style scoped>
.snapshot-label {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.snapshot-label__hint {
    font-size: 13px;
    color: var(--color-text-maxcontrast);
    line-height: 1.5;
}

.snapshot-label__error {
    padding: 8px 12px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
    background-color: color-mix(in srgb, var(--color-error) 15%, transparent);
    color: var(--color-error-text);
}
</style>
