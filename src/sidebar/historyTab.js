import { FileType, registerSidebarTab } from '@nextcloud/files'
import { defineAsyncComponent, defineCustomElement } from 'vue'
// eslint-disable-next-line import/no-unresolved -- Vite-only `?raw` suffix import; eslint-plugin-import's resolver doesn't understand Vite's raw-asset query imports
import HistoryIcon from '@mdi/svg/svg/history.svg?raw'

const tagName = 'gitcloud-history-sidebar-tab'

/**
 * Register the "GitCloud" tab in the Files app's sidebar.
 *
 * Nextcloud 33, 34 and 35 all build their sidebar from `@nextcloud/files`'
 * `registerSidebarTab()` (the old `OCA.Files.Sidebar.registerTab` API is gone from
 * all three). The Files app renders `<tagName>` and sets `active`, `node`, `folder`
 * and `view` on it as properties, so the tab is a Vue custom element - the same shape
 * core's own Versions tab uses (apps/files_versions/src/sidebar_tab.ts).
 */
export function registerHistorySidebarTab() {
	registerSidebarTab({
		id: 'gitcloud',
		tagName,
		// Just after core's Versions tab (90).
		order: 95,
		displayName: 'GitCloud',
		iconSvgInline: HistoryIcon,

		// Files only: a folder's history is the dashboard's "Roll back this folder…".
		// And only on the user's own storage, by the same `nc:mount-type` rule as
		// "Add to GitCloud" - group folders, received shares and external storages
		// can't be tracked. (Public share pages never load this script at all: only
		// the logged-in Files app's ViewController dispatches LoadAdditionalScriptsEvent.)
		/**
		 * @param {import('@nextcloud/files').ISidebarContext} context The node the sidebar is open on.
		 * @return {boolean} Whether to show the tab.
		 */
		enabled({ node }) {
			return node.type === FileType.File && !node.attributes?.['mount-type']
		},

		async onInit() {
			if (window.customElements.get(tagName)) {
				return
			}
			const FilesSidebarHistoryTab = defineAsyncComponent(() => import('../components/FilesSidebarHistoryTab.vue'))
			window.customElements.define(tagName, defineCustomElement(FilesSidebarHistoryTab, {
				shadowRoot: false,
			}))
		},
	})
}
