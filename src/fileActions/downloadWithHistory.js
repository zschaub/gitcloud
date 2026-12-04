import { registerFileAction } from '@nextcloud/files'
import { generateOcsUrl } from '@nextcloud/router'
import { createApp, h } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
// eslint-disable-next-line import/no-unresolved -- Vite-only `?raw` suffix import; eslint-plugin-import's resolver doesn't understand Vite's raw-asset query imports
import FolderDownloadIcon from '@mdi/svg/svg/folder-download-outline.svg?raw'
import { downloadBlob } from '../utils/download.ts'

/**
 * Shows why a download failed, in a dialog mounted for the purpose like
 * addToGitCloud.js mounts its commit dialog. The message comes from the server
 * ("This folder has no GitCloud history.", a size limit, ...), which the Files app's
 * own generic "action failed" toast couldn't say.
 *
 * @param {string} message The reason the download failed.
 * @return {Promise<void>} Resolves once the dialog is closed.
 */
function showError(message) {
	return new Promise((resolve) => {
		const mountEl = document.createElement('div')
		document.body.appendChild(mountEl)

		const app = createApp({
			data() {
				return { open: true }
			},
			methods: {
				/** @param {boolean} value Whether the dialog should stay open. */
				onUpdateOpen(value) {
					this.open = value
					if (!value) {
						app.unmount()
						mountEl.remove()
						resolve()
					}
				},
			},
			render() {
				return h(NcDialog, {
					open: this.open,
					name: 'Download with history',
					message,
					buttons: [{ label: 'Close', variant: 'primary' }],
					'onUpdate:open': this.onUpdateOpen,
				})
			},
		})

		app.mount(mountEl)
	})
}

export const downloadWithHistoryAction = {
	id: 'gitcloud-download-with-history',

	displayName() {
		return 'Download with GitCloud history'
	},

	iconSvgInline: () => FolderDownloadIcon,

	// One folder at a time, on the user's own home storage only - the same
	// `nc:mount-type` rule as addToGitCloud.js. Whether the folder has any history is
	// left to the server, which says so clearly if it hasn't.
	/**
	 * @param {import('@nextcloud/files').ActionContext} context The nodes the action was invoked on.
	 * @return {boolean} Whether to show the action for this selection.
	 */
	enabled(context) {
		return context.nodes.length === 1
			&& context.nodes[0].type === 'folder'
			&& !context.nodes[0].attributes?.['mount-type']
	},

	inline: () => false,

	// `null` is documented by @nextcloud/files 4.x as a silent result, so the Files
	// app adds no toast of its own on top of the dialog above (checked by hand, see
	// CHANGELOG 0.3.6).
	/**
	 * @param {import('@nextcloud/files').ActionContext} context The nodes the action was invoked on.
	 * @return {Promise<boolean|null>} True once the download started; null after a failure was shown.
	 */
	async exec(context) {
		const node = context.nodes[0]
		const error = await downloadBlob(
			generateOcsUrl('apps/gitcloud/export'),
			{ directory: node.path },
			`${node.basename}.zip`,
			'Failed to download the folder with its history.',
		)
		if (error === null) {
			return true
		}

		await showError(error)
		return null
	},

	order: 101,
}

export function registerDownloadWithHistoryAction() {
	registerFileAction(downloadWithHistoryAction)
}
