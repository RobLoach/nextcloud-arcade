// @vitest-environment happy-dom
import { beforeEach, describe, expect, test, vi } from 'vitest'

// What happened, in order, across the emulator and everything stopping
// with it.
const events = vi.hoisted(() => [])

// The saves still on their way, settled only when a test says so.
const pending = vi.hoisted(() => ({ sram: null, flush: null }))

const instance = vi.hoisted(() => ({
	pause: () => events.push('pause'),
	exit: () => events.push('exit'),
}))

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'alice' }) }))
vi.mock('@nextcloud/l10n', () => ({ translate: (app, text) => text }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) => (key === 'settings' ? { saves_folder: '/Saves' } : fallback),
}))
vi.mock('../../src/api.js', () => ({ api: vi.fn(async () => ({})) }))
vi.mock('../../src/panels/states.js', () => ({ uploadFailed: () => () => {} }))
vi.mock('../../src/dav.js', () => ({ davUrl: (path) => path }))
vi.mock('../../src/player.js', () => ({
	launchRom: async () => instance,
	recordRecent: () => () => events.push('play time'),
	startSramSync: () => () => {
		events.push('sram')
		return new Promise((resolve) => {
			pending.sram = resolve
		})
	},
}))
vi.mock('../../src/progress.js', () => ({
	showLoading: () => ({ update: () => {}, remove: () => {} }),
	showClosing: () => ({ say: () => {}, remove: () => events.push('closed') }),
}))
vi.mock('../../src/statecache.js', () => ({
	createStateCache: () => ({
		flush: () => {
			events.push('flush')
			return new Promise((resolve) => {
				pending.flush = resolve
			})
		},
		dispose: () => events.push('dispose'),
	}),
}))
vi.mock('../../src/toast.js', () => ({
	createFlash: () => ({ flash: () => {}, stop: () => events.push('messages') }),
}))
vi.mock('../../src/toolbar.js', () => ({
	attachToolbar: () => () => events.push('toolbar'),
}))

const { startSession } = await import('../../src/session.js')

const start = () => {
	const container = document.createElement('div')
	return startSession({
		canvas: document.createElement('canvas'),
		container,
		filename: '/Games/NES/game.nes',
		basename: 'game.nes',
	})
}

// Long enough for the awaits between one wait and the next to run.
const settle = () => new Promise((resolve) => setTimeout(resolve, 0))

beforeEach(() => {
	events.length = 0
	pending.sram = null
	pending.flush = null
	localStorage.clear()
})

describe('stopping a session', () => {
	test('pauses the game and lets go of the keys before waiting on the saves', async () => {
		const stop = await start()
		const stopped = stop()
		await settle()
		expect(events).toEqual(['pause', 'toolbar', 'play time', 'sram'])

		pending.sram()
		await settle()
		expect(events.at(-1)).toBe('flush')
		expect(events).not.toContain('exit')

		pending.flush()
		await stopped
		expect(events).toEqual(['pause', 'toolbar', 'play time', 'sram', 'flush', 'dispose', 'messages', 'exit', 'closed'])
	})

	test('still exits when the core will not pause', async () => {
		const error = vi.spyOn(console, 'error').mockImplementation(() => {})
		const pause = instance.pause
		instance.pause = () => {
			throw new Error('not ready')
		}
		try {
			const stop = await start()
			const stopped = stop()
			await settle()
			pending.sram()
			await settle()
			pending.flush()
			await stopped
			expect(events).toContain('exit')
			expect(error).toHaveBeenCalledWith('Arcade failed to pause', expect.any(Error))
		} finally {
			instance.pause = pause
			error.mockRestore()
		}
	})

	test('stops only once', async () => {
		const stop = await start()
		const first = stop()
		const second = stop()
		await settle()
		pending.sram()
		await settle()
		pending.flush()
		await Promise.all([first, second])
		expect(events.filter((event) => event === 'pause')).toHaveLength(1)
		expect(events.filter((event) => event === 'exit')).toHaveLength(1)
	})
})
