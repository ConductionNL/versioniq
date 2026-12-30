// SPDX-License-Identifier: EUPL-1.2
// @spec openspec/changes/archive/2026-11-20-inventory-export-sbom-metrics/specs/inventory-export/spec.md#requirement-an-admin-exports-the-inventory-as-an-sbom
import { afterEach, describe, expect, it, vi } from 'vitest'
import { currentSbomPath, downloadSbom, fileNameOf, SBOM_PATH } from './sbomDownload.ts'

vi.mock('../ocs.ts', () => ({
	apiUrl: (path: string) => `https://cloud.example${path}`,
	ocsHeaders: { 'OCS-APIRequest': 'true' },
}))

describe('fileNameOf', () => {
	it('reads a quoted file name from the header', () => {
		expect(fileNameOf('attachment; filename="inventory.cdx.json"', 'fallback.json')).toBe('inventory.cdx.json')
	})

	it('reads an unquoted file name and ignores the case of the key', () => {
		expect(fileNameOf('attachment; FileName=inventory.spdx.json', 'fallback.json')).toBe('inventory.spdx.json')
	})

	it('stops at a following parameter', () => {
		expect(fileNameOf('attachment; filename=a.json; size=3', 'fallback.json')).toBe('a.json')
	})

	it('uses the fallback when the header is missing or names no file', () => {
		expect(fileNameOf(null, 'fallback.json')).toBe('fallback.json')
		expect(fileNameOf('inline', 'fallback.json')).toBe('fallback.json')
	})
})

describe('currentSbomPath', () => {
	it('adds the format to the SBOM route', () => {
		expect(currentSbomPath('cyclonedx')).toBe(`${SBOM_PATH}?format=cyclonedx`)
		expect(currentSbomPath('spdx')).toBe(`${SBOM_PATH}?format=spdx`)
	})
})

describe('downloadSbom', () => {
	afterEach(() => {
		vi.unstubAllGlobals()
		vi.restoreAllMocks()
	})

	it('throws with the status when the route refuses', async () => {
		vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 403 }))

		await expect(downloadSbom('/x', 'f.json')).rejects.toThrow('HTTP 403')
	})

	it('fetches with the OCS header and saves the blob under the name the server gave', async () => {
		const fetchMock = vi.fn().mockResolvedValue({
			ok: true,
			status: 200,
			blob: async () => 'blob-data',
			headers: { get: () => 'attachment; filename="server.json"' },
		})
		vi.stubGlobal('fetch', fetchMock)
		const created = vi.fn().mockReturnValue('blob:one')
		const revoked = vi.fn()
		vi.stubGlobal('URL', { createObjectURL: created, revokeObjectURL: revoked })
		const link = { href: '', download: '', click: vi.fn(), remove: vi.fn() }
		vi.stubGlobal('document', { createElement: vi.fn().mockReturnValue(link), body: { appendChild: vi.fn() } })

		await downloadSbom('/path?format=spdx', 'fallback.json')

		expect(fetchMock).toHaveBeenCalledWith('https://cloud.example/path?format=spdx', { headers: { 'OCS-APIRequest': 'true' } })
		expect(created).toHaveBeenCalledWith('blob-data')
		expect(link.href).toBe('blob:one')
		expect(link.download).toBe('server.json')
		expect(link.click).toHaveBeenCalledTimes(1)
		expect(link.remove).toHaveBeenCalledTimes(1)
		expect(revoked).toHaveBeenCalledWith('blob:one')
	})
})
