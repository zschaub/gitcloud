<script setup lang="ts">
// The Files app sidebar's "GitCloud" tab: the selected file's snapshot timeline,
// with diffs and rollback. Mounted by the Files app as a custom element (see
// src/sidebar/historyTab.js), which sets the props below as DOM properties.
import type { IFolder, INode, IView } from '@nextcloud/files'
import { emit } from '@nextcloud/event-bus'
import { getClient, getDefaultPropfind, getRootPath, resultToNode } from '@nextcloud/files/dav'
import FileHistoryTimeline from './FileHistoryTimeline.vue'

const props = defineProps<{
    active: boolean;
    node: INode;
    // Part of the sidebar-tab contract but unused here. On Nextcloud 35 both may be
    // undefined, since its sidebar can also open outside the Files app.
    // eslint-disable-next-line vue/no-unused-properties
    folder?: IFolder;
    // eslint-disable-next-line vue/no-unused-properties
    view?: IView;
}>()

// A rollback rewrites the file outside the Files app, so its list row, preview and
// the sidebar header still show the old size, mtime and etag. Re-read the node over
// WebDAV (the same way the Files app's own fetchNode() does) and announce it with
// `files:node:updated`, the event core's Versions tab emits after a restore; the
// Files app subscribes to it on Nextcloud 33, 34 and 35.
async function onRolledBack() {
	try {
		const result = await getClient().stat(`${getRootPath()}${props.node.path}`, {
			details: true,
			data: getDefaultPropfind(),
		})
		// stat() with `details: true` resolves to { data: FileStat, ... }.
		const { data } = result as { data: Parameters<typeof resultToNode>[0] }
		emit('files:node:updated', resultToNode(data))
	} catch {
		// The rollback itself succeeded and its result banner is already showing; a
		// stale row until the next reload is the only consequence.
	}
}
</script>

<template>
	<div class="gitcloud-sidebar-tab">
		<FileHistoryTimeline v-if="active"
			:key="node.fileid ?? node.source"
			:file-path="node.path"
			empty-text="This file isn't tracked by GitCloud yet. Use “Add to GitCloud” to commit it."
			@rolled-back="onRolledBack" />
	</div>
</template>

<style scoped>
.gitcloud-sidebar-tab {
    /* NcAppSidebarTab already pads its content. */
    --gitcloud-history-padding: 0;
    display: flex;
    flex-direction: column;
    padding-top: 8px;
}
</style>
