import { createApp, h, ref } from 'vue'

/**
 * Mounts a dialog component outside the Files app's own Vue tree, for a file action
 * to show, and tears it down again once the dialog closes itself (`update:open` false).
 *
 * @param {import('vue').Component} component The dialog; it must take an `open` prop.
 * @param {object} props Its other props and listeners.
 * @return {Promise<void>} Resolves once the dialog is closed.
 */
export function mountDialog(component, props) {
	return new Promise((resolve) => {
		const mountEl = document.createElement('div')
		document.body.appendChild(mountEl)

		const open = ref(true)
		const app = createApp({
			render: () => h(component, {
				...props,
				open: open.value,
				'onUpdate:open': (/** @type {boolean} */ value) => {
					open.value = value
					if (!value) {
						app.unmount()
						mountEl.remove()
						resolve()
					}
				},
			}),
		})

		app.mount(mountEl)
	})
}
