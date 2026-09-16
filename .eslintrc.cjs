module.exports = {
	extends: [
		'@nextcloud/eslint-config/vue3',
		// Not part of @nextcloud/eslint-config, which is why the whole dashboard could
		// ship with no keyboard path to Directory Detail and an unlabelled commit
		// checkbox (#GC-Phase3-Bug-16/-17) without anything flagging it.
		'plugin:vuejs-accessibility/recommended',
	],
	rules: {
		'jsdoc/require-jsdoc': 'off',
		'vue/first-attribute-linebreak': 'off',
		// Enabling the accessibility preset above also switches this on, and it then
		// fails trying to parse @nextcloud/files' *own* published dist bundle
		// ("Unexpected token =") - a finding about a dependency's build output, not
		// about this app's source, and one nothing here can act on.
		'import/namespace': 'off',
	},
}
