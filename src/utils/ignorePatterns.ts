/**
 * The settings pages edit ignore patterns as one textarea, one pattern per line; the
 * server normalizes (trims, drops blanks and `#` comments, de-duplicates) and returns
 * the list it saved.
 *
 * @param patterns Patterns as stored.
 */
export function patternsToText(patterns: string[]): string {
	return patterns.join('\n')
}

/**
 * @param text Textarea contents, one pattern per line.
 */
export function textToPatterns(text: string): string[] {
	return text.split(/\r?\n/)
}
