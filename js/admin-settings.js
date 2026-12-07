/**
 * Administration → Groups: "Delete a group" (hand-written, not built by webpack).
 *
 * An administrator picks any group and deletes it through the same API the owner's
 * "Delete group" uses (DELETE /api/v1/groups/{gid}; the server lets administrators
 * through). Deleting a group also deletes its members' grant folders - said in the
 * confirmation.
 */
(function () {
	'use strict'
	const t = (s, v) => (window.t ? window.t('user_group_admin', s, v) : s)

	function init() {
		const input = document.getElementById('uga-delete-gid')
		const btn = document.getElementById('uga-delete-btn')
		const info = document.getElementById('uga-delete-info')
		const data = document.getElementById('uga-delete-data')
		if (!input || !btn || !info || !data) {
			return
		}
		let groups = []
		try {
			groups = JSON.parse(data.textContent || '[]')
		} catch (e) {
			groups = []
		}
		const find = (gid) => groups.find((g) => g.gid === gid)

		function describe(g) {
			let s = t('Owner: {owner}. Members: {n}.', { owner: g.owner || t('none'), n: g.members })
			if (g.grant) {
				s += ' ' + t('It grants storage: its members\' grant folders and their contents will be deleted.')
			}
			return s
		}

		input.addEventListener('input', () => {
			const g = find(input.value)
			btn.disabled = !g
			info.textContent = g ? describe(g) : ''
		})

		btn.addEventListener('click', async () => {
			const g = find(input.value)
			if (!g) {
				return
			}
			const question = t('Delete the group "{gid}"?', { gid: g.gid }) + '\n\n' + describe(g) + '\n\n'
				+ t('This cannot be undone.')
			if (!window.confirm(question)) {
				return
			}
			btn.disabled = true
			info.textContent = t('Deleting …')
			try {
				const url = window.OC.linkToOCS('apps/user_group_admin/api/v1/groups', 2) + encodeURIComponent(g.gid) + '?format=json'
				const res = await fetch(url, {
					method: 'DELETE',
					credentials: 'same-origin',
					headers: { requesttoken: window.OC.requestToken, 'OCS-APIRequest': 'true', Accept: 'application/json' },
				})
				const body = await res.json().catch(() => null)
				const ok = res.ok && body?.ocs?.meta?.status === 'ok'
				if (!ok) {
					throw new Error(body?.ocs?.data?.message || body?.ocs?.meta?.message || ('HTTP ' + res.status))
				}
				groups = groups.filter((x) => x.gid !== g.gid)
				document.querySelectorAll('#uga-delete-groups option').forEach((o) => {
					if (o.value === g.gid) o.remove()
				})
				input.value = ''
				info.textContent = t('The group "{gid}" was deleted.', { gid: g.gid })
			} catch (e) {
				btn.disabled = false
				info.textContent = t('Could not delete the group: {error}', { error: e.message })
			}
		})
	}

	// Grant exceptions: a member's own grant-folder size (PUT .../members/{uid}/grant, admins only).
	function initGrantExceptions() {
		const gid = document.getElementById('uga-ge-gid')
		const uid = document.getElementById('uga-ge-uid')
		const size = document.getElementById('uga-ge-size')
		const set = document.getElementById('uga-ge-set')
		const info = document.getElementById('uga-ge-info')
		if (!gid || !uid || !size || !set || !info) {
			return
		}
		async function save(g, u, sz) {
			const url = window.OC.linkToOCS('apps/user_group_admin/api/v1/groups', 2)
				+ encodeURIComponent(g) + '/members/' + encodeURIComponent(u) + '/grant?format=json'
			const res = await fetch(url, {
				method: 'PUT',
				credentials: 'same-origin',
				headers: { requesttoken: window.OC.requestToken, 'OCS-APIRequest': 'true', Accept: 'application/json', 'Content-Type': 'application/json' },
				body: JSON.stringify({ size: sz }),
			})
			const body = await res.json().catch(() => null)
			if (!(res.ok && body?.ocs?.meta?.status === 'ok')) {
				throw new Error(body?.ocs?.data?.message || body?.ocs?.meta?.message || ('HTTP ' + res.status))
			}
		}
		set.addEventListener('click', async () => {
			if (!gid.value.trim() || !uid.value.trim() || !size.value.trim()) {
				info.textContent = t('Give group, member and size.')
				return
			}
			set.disabled = true
			try {
				await save(gid.value.trim(), uid.value.trim(), size.value.trim())
				window.location.reload()
			} catch (e) {
				info.textContent = t('Could not set it: {error}', { error: e.message })
				set.disabled = false
			}
		})
		document.querySelectorAll('.uga-ge-remove').forEach((btn) => {
			btn.addEventListener('click', async () => {
				btn.disabled = true
				try {
					await save(btn.dataset.gid, btn.dataset.uid, '')
					window.location.reload()
				} catch (e) {
					info.textContent = t('Could not remove it: {error}', { error: e.message })
					btn.disabled = false
				}
			})
		})
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => { init(); initGrantExceptions() })
	} else {
		init()
		initGrantExceptions()
	}
})()
