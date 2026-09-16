import { computed, type ComputedRef } from 'vue'

interface DialogButton {
	label: string
	variant: 'tertiary' | 'primary' | 'error'
	disabled?: boolean
	callback: () => unknown
}

interface ConfirmButtonsOptions {
	/** Label of the confirming button while idle, e.g. 'Rollback'. */
	label: string
	/** Label of the confirming button while its action is running, e.g. 'Rolling back…'. */
	busyLabel: string
	/** 'error' for a destructive action, 'primary' otherwise. */
	variant: 'primary' | 'error'
	/**
	 * Whether the action is currently running. A getter rather than a ref, so a caller
	 * whose own state isn't a boolean ref (e.g. a `'loading' | 'success'` status
	 * string) needs no wrapper.
	 */
	busy: () => boolean
	/** Any additional reason to keep the confirming button disabled. */
	disabled?: () => boolean
	onCancel: () => unknown
	onConfirm: () => unknown
}

/**
 * The Cancel + confirm button pair every NcDialog in this app uses. Five near-identical
 * copies of this array existed before, differing only in their labels, variant and
 * handlers.
 *
 * It also owns what used to be an unexplained `return false` at the end of each confirm
 * handler: NcDialogButton emits its `click` (which is what closes the dialog) only when
 * the callback resolves to something other than `false`, and every handler here already
 * closes the dialog itself once it knows the outcome. Returning `false` centrally means
 * individual handlers no longer have to remember to, and the reason is written down once
 * instead of being folklore repeated in six places.
 *
 * @param options Labels, variant, busy/disabled getters and the two handlers.
 */
export function useConfirmButtons(options: ConfirmButtonsOptions): ComputedRef<DialogButton[]> {
	return computed(() => {
		const busy = options.busy()

		return [
			{
				label: 'Cancel',
				variant: 'tertiary' as const,
				callback: options.onCancel,
			},
			{
				label: busy ? options.busyLabel : options.label,
				variant: options.variant,
				disabled: busy || (options.disabled?.() ?? false),
				// Awaited by NcDialogButton, which shows a spinner for the duration.
				callback: async () => {
					await options.onConfirm()
					return false
				},
			},
		]
	})
}
