import axios from '@nextcloud/axios'
import { extractBlobErrorMessage } from './ocs'

/**
 * The filename a `Content-Disposition` header names, preferring the RFC 5987
 * `filename*=UTF-8''…` form (which carries non-ASCII names) over the plain `filename="…"`.
 *
 * @param header The header's value, if the response had one.
 * @param fallback Name to use when the header names none.
 */
export function filenameFromContentDisposition(header: string | undefined, fallback: string): string {
	if (!header) {
		return fallback
	}

	const extended = /filename\*=UTF-8''([^;]+)/i.exec(header)
	if (extended) {
		try {
			return decodeURIComponent(extended[1].trim())
		} catch {
			// Malformed encoding: fall through to the plain form.
		}
	}

	const plain = /filename="([^"]*)"/i.exec(header)
	return plain?.[1] || fallback
}

/**
 * Downloads a file served by one of GitCloud's OCS routes and hands it to the browser
 * as a normal "Save as". The request goes through axios rather than a plain link, since
 * OCS routes need the request token and the `OCS-APIRequest` header that a link can't send.
 *
 * @param url The route's full URL (from generateOcsUrl).
 * @param params Query parameters.
 * @param fallbackName Filename to use when the response doesn't name one.
 * @param errorFallback Message to use when a failure carries no OCS message.
 * @return Null on success, or the message explaining why the download failed.
 */
export async function downloadBlob(url: string, params: Record<string, string>, fallbackName: string, errorFallback: string): Promise<string | null> {
	try {
		const response = await axios.get(url, { params, responseType: 'blob' })
		const objectUrl = window.URL.createObjectURL(response.data as Blob)
		const link = document.createElement('a')
		link.href = objectUrl
		link.download = filenameFromContentDisposition(response.headers['content-disposition'], fallbackName)
		document.body.appendChild(link)
		link.click()
		link.remove()
		window.URL.revokeObjectURL(objectUrl)
		return null
	} catch (error) {
		return extractBlobErrorMessage(error, errorFallback)
	}
}
