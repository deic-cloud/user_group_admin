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

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init)
	} else {
		init()
	}
})()
