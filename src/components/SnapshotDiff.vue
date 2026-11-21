<script setup lang="ts">
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { computed, ref, watch } from 'vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { extractErrorMessage } from '../utils/ocs'

/**
 * Read-only unified diff, in one of two modes:
 * - a snapshot (GET /diff): "parent" shows what the snapshot changed; "current" shows
 *   what rolling back to it would change on disk;
 * - `workingTree` (GET /working-diff): what changed in the file on disk since its last
 *   commit, for the commit dialog's preview.
 */
const props = withDefaults(defineProps<{
    filePath: string;
    snapshotId?: number;
    against?: 'parent' | 'current';
    workingTree?: boolean;
}>(), {
	snapshotId: 0,
	against: 'parent',
	workingTree: false,
})

interface DiffLine {
    kind: 'add' | 'remove' | 'hunk' | 'context' | 'note';
    text: string;
}

const isLoading = ref(false)
const loadError = ref('')
const rawDiff = ref('')
const binary = ref(false)
const truncated = ref(false)

async function loadDiff() {
	isLoading.value = true
	loadError.value = ''
	rawDiff.value = ''
	binary.value = false
	truncated.value = false
	try {
		const response = props.workingTree
			? await axios.get(generateOcsUrl('apps/gitcloud/working-diff'), {
				params: { filePath: props.filePath },
			})
			: await axios.get(generateOcsUrl('apps/gitcloud/diff'), {
				params: { filePath: props.filePath, snapshotId: props.snapshotId, against: props.against },
			})
		const data = response.data.ocs.data
		rawDiff.value = data.diff
		binary.value = data.binary
		truncated.value = data.truncated
	} catch (error) {
		loadError.value = extractErrorMessage(error, props.workingTree ? 'Failed to load the changes to this file.' : 'Failed to load the changes for this snapshot.')
	} finally {
		isLoading.value = false
	}
}

watch(() => [props.filePath, props.snapshotId, props.against, props.workingTree], loadDiff, { immediate: true })

// git's file headers (diff --git, index, ---/+++, mode lines) are noise here: the drawer
// already names the file, so rendering starts at the first hunk.
const lines = computed<DiffLine[]>(() => {
	const result: DiffLine[] = []
	let inHunk = false
	for (const text of rawDiff.value.split('\n')) {
		if (text.startsWith('@@')) {
			inHunk = true
			result.push({ kind: 'hunk', text })
		} else if (!inHunk) {
			continue
		} else if (text.startsWith('+')) {
			result.push({ kind: 'add', text })
		} else if (text.startsWith('-')) {
			result.push({ kind: 'remove', text })
		} else if (text.startsWith('\\')) {
			result.push({ kind: 'note', text })
		} else if (text.startsWith('diff --git')) {
			inHunk = false
		} else {
			result.push({ kind: 'context', text })
		}
	}
	return result
})

const isEmpty = computed(() => !binary.value && lines.value.length === 0)

const emptyMessage = computed(() => {
	if (props.workingTree) {
		return 'No changes since the last commit.'
	}
	return props.against === 'current' ? 'The file already matches this snapshot.' : 'No content changes in this snapshot.'
})

const codeLabel = computed(() => {
	if (props.workingTree) {
		return 'Changes since the last commit'
	}
	return props.against === 'current' ? 'Changes a rollback would make' : 'Changes in this snapshot'
})
</script>

<template>
	<div class="snapshot-diff">
		<div v-if="isLoading"
			class="snapshot-diff__loading"
			role="status"
			aria-label="Loading changes">
			<NcLoadingIcon :size="20" />
		</div>
		<p v-else-if="loadError" class="snapshot-diff__notice snapshot-diff__notice--error" role="alert">
			{{ loadError }}
		</p>
		<p v-else-if="binary" class="snapshot-diff__notice" role="status">
			This is a binary file, so its changes can't be shown as text.
		</p>
		<p v-else-if="isEmpty" class="snapshot-diff__notice" role="status">
			{{ emptyMessage }}
		</p>
		<template v-else>
			<!-- eslint-disable-next-line vuejs-accessibility/no-noninteractive-tabindex -- scrollable region must be keyboard-scrollable -->
			<pre class="snapshot-diff__code" tabindex="0" :aria-label="codeLabel"><span
				v-for="(line, index) in lines"
				:key="index"
				class="snapshot-diff__line"
				:class="`snapshot-diff__line--${line.kind}`">{{ line.text || ' ' }}</span></pre>
			<p v-if="truncated" class="snapshot-diff__notice" role="status">
				This diff is too long to show in full; only the beginning is shown.
			</p>
		</template>
	</div>
</template>

<style scoped>
.snapshot-diff {
    margin-top: 8px;
}

.snapshot-diff__loading {
    display: flex;
    justify-content: flex-start;
    padding: 6px 0;
}

.snapshot-diff__notice {
    font-size: 12px;
    color: var(--color-text-maxcontrast);
    margin: 6px 0;
}

.snapshot-diff__notice--error {
    color: var(--color-error-text);
}

.snapshot-diff__code {
    margin: 0;
    max-height: 320px;
    overflow: auto;
    border: 1px solid var(--color-border);
    border-radius: 6px;
    background-color: var(--color-background-hover);
    font-family: ui-monospace, monospace;
    font-size: 12px;
    line-height: 1.5;
    white-space: pre;
}

.snapshot-diff__line {
    display: block;
    padding-inline: 8px;
    min-width: max-content;
}

.snapshot-diff__line--add {
    background-color: color-mix(in srgb, var(--color-success) 20%, transparent);
    color: var(--color-success-text);
}

.snapshot-diff__line--remove {
    background-color: color-mix(in srgb, var(--color-error) 20%, transparent);
    color: var(--color-error-text);
}

.snapshot-diff__line--hunk,
.snapshot-diff__line--note {
    color: var(--color-text-maxcontrast);
}
</style>
