// @vitest-environment happy-dom
import { afterEach, describe, expect, test, vi } from 'vitest'

vi.mock('@nextcloud/initial-state', () => ({ loadState: (app, key, fallback) => fallback }))
vi.mock('@nextcloud/l10n', () => ({ translate: (app, text) => text, translatePlural: (app, one) => one }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))
// An empty library is enough for there to be a page to draw.
vi.mock('../../src/api.js', () => ({
	api: async () => ({ json: async () => ({ games: [], total: 0, limit: 60 }) }),
	encodePath: (path) => path,
}))
// The gamepad poll is beside the point, and happy-dom has no gamepads.
vi.mock('../../src/librarypad.js', () => ({ attachLibraryGamepad: () => {} }))

afterEach(() => {
	vi.unstubAllGlobals()
	vi.resetModules()
})

describe('the library with the browser storage blocked', () => {
	test('still loads, and still draws', async () => {
		// What a browser with storage turned off does: even asking throws.
		const blocked = () => {
			throw new DOMException('The operation is insecure.', 'SecurityError')
		}
		const storage = { getItem: blocked, setItem: blocked, removeItem: blocked, clear: blocked, key: blocked }
		vi.stubGlobal('localStorage', storage)
		vi.stubGlobal('sessionStorage', storage)

		const { renderLibrary } = await import('../../src/library.js')
		const container = document.createElement('div')
		const onError = vi.fn()
		await renderLibrary(container, onError)
		expect(onError).not.toHaveBeenCalled()
		expect(container.childElementCount).toBeGreaterThan(0)

		// Picking a view has nowhere to be remembered, and is taken anyway.
		container.querySelector('[aria-label="List view"]').click()
		expect(container.querySelector('[aria-label="List view"]').getAttribute('aria-pressed')).toBe('true')
	})
})
