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
 *   commit, for the commit dialog's preview;
 * - `directory` (GET /directory-diff): what rolling a whole folder back to the point in
 *   time marked by `snapshotId` would change on disk. This diff spans several files, so
 *   each file's header is kept as a heading instead of being dropped.
 */
const props = withDefaults(defineProps<{
    filePath?: string;
    snapshotId?: number;
    against?: 'parent' | 'current';
    workingTree?: boolean;
    directory?: string;
}>(), {
	filePath: '',
	snapshotId: 0,
	against: 'parent',
	workingTree: false,
	directory: '',
})

interface DiffLine {
    kind: 'add' | 'remove' | 'hunk' | 'context' | 'note' | 'file';
    text: string;
}

const isLoading = ref(false)
const loadError = ref('')
const rawDiff = ref('')
const binary = ref(false)
const truncated = ref(false)
// Directory mode only: files left out of the folder rollback because they were renamed since.
const skippedRenamed = ref<string[]>([])

async function loadDiff() {
	isLoading.value = true
	loadError.value = ''
	rawDiff.value = ''
	binary.value = false
	truncated.value = false
	skippedRenamed.value = []
	try {
		let url = generateOcsUrl('apps/gitcloud/diff')
		let params: Record<string, string | number> = { filePath: props.filePath, snapshotId: props.snapshotId, against: props.against }
		if (props.directory) {
			url = generateOcsUrl('apps/gitcloud/directory-diff')
			params = { directory: props.directory, snapshotId: props.snapshotId }
		} else if (props.workingTree) {
			url = generateOcsUrl('apps/gitcloud/working-diff')
			params = { filePath: props.filePath }
		}
		const response = await axios.get(url, { params })
		const data = response.data.ocs.data
		rawDiff.value = data.diff
		binary.value = data.binary
		truncated.value = data.truncated
		skippedRenamed.value = Array.isArray(data.skippedRenamed) ? data.skippedRenamed : []
	} catch (error) {
		let fallback = props.workingTree ? 'Failed to load the changes to this file.' : 'Failed to load the changes for this snapshot.'
		if (props.directory) {
			fallback = 'Failed to load the changes to this folder.'
		}
		loadError.value = extractErrorMessage(error, fallback)
	} finally {
		isLoading.value = false
	}
}

watch(() => [props.filePath, props.snapshotId, props.against, props.workingTree, props.directory], loadDiff, { immediate: true })

/**
 * The file a `diff --git a/<path> b/<path>` header names. Falls back to the raw header
 * when git had to quote the paths (e.g. a name with special characters).
 *
 * @param header The `diff --git` line.
 */
function headerFileName(header: string): string {
	const rest = header.slice('diff --git '.length)
	// `a/… b/…`, or `b/… a/…` for a reversed (`-R`) diff such as a rollback preview.
	const match = rest.match(/^[ab]\/(.*) [ab]\/\1$/)
	return match ? match[1] : rest
}

// git's file headers (diff --git, index, ---/+++, mode lines) are noise for a single file:
// the drawer already names it, so rendering starts at the first hunk. A folder diff keeps
// each `diff --git` line as a file heading, plus git's "Binary files differ" line for a
// binary file, since there is no other way to tell which file a hunk belongs to.
const lines = computed<DiffLine[]>(() => {
	const result: DiffLine[] = []
	let inHunk = false
	for (const text of rawDiff.value.split('\n')) {
		if (props.directory && text.startsWith('diff --git ')) {
			inHunk = false
			result.push({ kind: 'file', text: headerFileName(text) })
		} else if (props.directory && !inHunk && text.startsWith('Binary files ')) {
			result.push({ kind: 'note', text: 'Binary file changed; its changes can\'t be shown as text.' })
		} else if (text.startsWith('@@')) {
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
	if (props.directory) {
		return 'The folder already matches this point in time.'
	}
	if (props.workingTree) {
		return 'No changes since the last commit.'
	}
	return props.against === 'current' ? 'The file already matches this snapshot.' : 'No content changes in this snapshot.'
})

const codeLabel = computed(() => {
	if (props.directory) {
		return 'Changes the folder rollback would make'
	}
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
		<p v-if="!isLoading && !loadError && skippedRenamed.length > 0" class="snapshot-diff__notice" role="status">
			{{ skippedRenamed.length === 1 ? "1 file has" : `${skippedRenamed.length} files have` }}
			been renamed since then and will be skipped: {{ skippedRenamed.join(", ") }}.
			Roll {{ skippedRenamed.length === 1 ? "it" : "them" }} back individually from History.
		</p>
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

.snapshot-diff__line--file {
    font-weight: 700;
    color: var(--color-main-text);
    background-color: var(--color-background-dark);
    border-block: 1px solid var(--color-border);
}

.snapshot-diff__line--hunk,
.snapshot-diff__line--note {
    color: var(--color-text-maxcontrast);
}
</style>
