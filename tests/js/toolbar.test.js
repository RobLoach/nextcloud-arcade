// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'

// The toolbar is put together for real, on a real DOM: it is how the keys
// travel through it that is under test. What it hangs off -- the server,
// the panels' own contents, the resume offer, the emulator -- is stood in
// for.

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => null }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))
vi.mock('@nextcloud/l10n', () => ({
	translate: (app, text, params = {}) =>
		text.replace(/\{(\w+)\}/g, (whole, key) => params[key] ?? whole),
}))
vi.mock('../../src/api.js', () => ({ AUTO_SLOT: -1, dav: vi.fn() }))
vi.mock('../../src/dav.js', () => ({ davUrl: (path) => path, makeFolder: vi.fn() }))
vi.mock('../../src/sidebar.js', () => ({ hasFilesSidebar: () => false, showDetails: vi.fn() }))
vi.mock('../../src/startslot.js', () => ({ takeStartSlot: () => null }))
vi.mock('../../src/touch.js', () => ({
	attachTouchControls: vi.fn(),
	isTouchDevice: () => false,
	isTouchPrimary: () => false,
}))
vi.mock('../../src/panels/resume.js', () => ({ offerResume: () => Promise.resolve() }))
vi.mock('../../src/panels/gallery.js', () => ({ createGalleryPanel: vi.fn() }))
// A panel the way the real one is built: a dialog the focus can be put
// on, with a button of its own inside.
vi.mock('../../src/panels/states.js', () => ({
	createStatesPanel: () => {
		const element = document.createElement('div')
		element.className = 'arcade-states hidden'
		element.tabIndex = -1
		const slot = document.createElement('button')
		slot.className = 'arcade-states-slot'
		element.appendChild(slot)
		return { element, refresh: () => {}, load: () => {}, save: () => {} }
	},
	databaseBroken: () => '',
	whyFailed: () => '',
}))

const { attachToolbar } = await import('../../src/toolbar.js')

let container
let detach
let onClose
let instance
// The Viewer's modal hears Escape on the window, after everything else.
let viewerHeard

const press = (code) => {
	const event = new KeyboardEvent('keydown', { code, key: code, bubbles: true, cancelable: true })
	;(document.activeElement ?? document.body).dispatchEvent(event)
	return event
}
const buttonNamed = (label) => container.querySelector(`button[aria-label="${label}"]`)

beforeEach(() => {
	container = document.createElement('div')
	document.body.appendChild(container)
	onClose = vi.fn(() => new Promise(() => {}))
	viewerHeard = vi.fn()
	instance = { pause: vi.fn(), resume: vi.fn(), restart: vi.fn(), sendCommand: vi.fn(), screenshot: vi.fn() }
	window.addEventListener('keydown', viewerHeard)
	detach = attachToolbar({
		container,
		instance,
		romPath: '/Games/Chrono.sfc',
		romName: 'Chrono.sfc',
		// Escape bound to closing the game, as it is out of the box, and
		// Space to pausing it.
		settings: { hotkeys: { closeGame: 'Escape', pause: 'Space' } },
		closeUrl: '/apps/arcade',
		onClose,
		flash: vi.fn(),
		stateCache: { list: () => Promise.resolve({ states: [] }), prefetch: () => {} },
	})
})

afterEach(() => {
	detach()
	window.removeEventListener('keydown', viewerHeard)
	container.remove()
})

describe('Escape', () => {
	test('closes an open panel holding the focus, and hands the focus back', () => {
		const statesButton = buttonNamed('Save states')
		statesButton.click()
		const panel = container.querySelector('.arcade-states')
		expect(panel.classList.contains('hidden')).toBe(false)
		panel.querySelector('button').focus()

		const event = press('Escape')

		expect(panel.classList.contains('hidden')).toBe(true)
		expect(statesButton.getAttribute('aria-expanded')).toBe('false')
		expect(document.activeElement).toBe(statesButton)
		expect(event.defaultPrevented).toBe(true)
		expect(viewerHeard).not.toHaveBeenCalled()
		expect(onClose).not.toHaveBeenCalled()
	})

	test('closes the actions menu from inside it, and does not close the game', () => {
		const actionsButton = buttonNamed('Actions')
		actionsButton.click()
		const menu = container.querySelector('.arcade-actions-menu')
		expect(menu.classList.contains('hidden')).toBe(false)
		expect(menu.contains(document.activeElement)).toBe(true)

		const event = press('Escape')

		expect(menu.classList.contains('hidden')).toBe(true)
		expect(document.activeElement).toBe(actionsButton)
		expect(event.defaultPrevented).toBe(true)
		expect(viewerHeard).not.toHaveBeenCalled()
		expect(onClose).not.toHaveBeenCalled()
	})

	test('leaves the other keys to the focused button in the chrome', () => {
		const statesButton = buttonNamed('Save states')
		statesButton.click()
		container.querySelector('.arcade-states button').focus()

		const event = press('Space')

		expect(event.defaultPrevented).toBe(false)
		expect(instance.pause).not.toHaveBeenCalled()
		expect(container.querySelector('.arcade-states').classList.contains('hidden')).toBe(false)
	})
})
