/* global OC */
import axios from '@nextcloud/axios'
import { getCurrentUser } from '@nextcloud/auth'
import { DefaultType, File, FileListFilter, Folder, Permission, getFileActions, getNavigation, registerFileAction, registerFileListFilter, View } from '@nextcloud/files'
import { getDefaultPropfind, parsePermissions } from '@nextcloud/files/dav'
import { t } from '@nextcloud/l10n'
import { createClient } from 'webdav'
import EyeSvg from '@mdi/svg/svg/eye.svg?raw'
import GiftSvg from '@mdi/svg/svg/gift-outline.svg?raw'
import FolderSvg from '@mdi/svg/svg/folder-outline.svg?raw'
import BinocularsSvg from '@mdi/svg/svg/binoculars.svg?raw'
import { registerGrantTransferAction } from './grant-transfer.js'

const OCS        = '/ocs/v2.php/apps/user_group_admin/api/v1'
const PARENT_ID  = 'uga-grants'
const GRANT_DIR  = '.uga_grants'

// Hide the .uga_grants dotfolder from the normal Files view (also catches legacy 'Grants')
try {
	class HideGrantDirFilter extends FileListFilter {
		filter(nodes) { return nodes.filter(n => n.basename !== '.uga_grants' && n.basename !== 'Grants') }
	}
	registerFileListFilter(new HideGrantDirFilter('uga-hide-grant-dir'))
} catch (e) {
	console.error('[user_group_admin] Failed to register file list filter', e)
}

function grantBaseUrl(gid) {
	return window.location.origin + (OC.webroot || '') + '/remote.php/grants/' + gid
}

function memberDavBase(gid) {
	// Standard NC DAV path for the current user's grant folder, ENCODED: this is
	// the base URL handed to the WebDAV client, which requests it as it is.
	const uid = getCurrentUser()?.uid ?? ''
	return window.location.origin + (OC.webroot || '')
		+ '/remote.php/dav/files/' + encodeURIComponent(uid)
		+ '/' + GRANT_DIR + '/' + encodeURIComponent(gid)
}

/**
 * The same location as a node SOURCE, which must be written the way Nextcloud's
 * own Files view writes it: account and group names RAW. The files library
 * refuses any node whose root ('/files/<uid>') does not appear literally in its
 * source ("Root must be part of the source"), so an encoded '@' in an e-mail
 * account name broke every grant folder on the real service while the pods'
 * plain test names (alice, bob) never showed it. A raw group name also keeps
 * node.path free of %20s, which getGrantContents parses the group id back out of.
 * Keeping member nodes on /remote.php/dav/ keeps chunked uploads inside the DAV
 * tree, so NC's QuotaPlugin can check the Destination header.
 */
function memberSourceBase(gid) {
	const uid = getCurrentUser()?.uid ?? ''
	return window.location.origin + (OC.webroot || '')
		+ '/remote.php/dav/files/' + uid
		+ '/' + GRANT_DIR + '/' + gid
}

/**
 * Build a Folder or File node for a grant folder.
 *
 * isOwner=false (member): source uses the standard /remote.php/dav/ URL so that
 * @nextcloud/upload's chunked upload Destination header stays within the DAV tree
 * and NC's QuotaPlugin doesn't throw when calculating free space.
 *
 * isOwner=true: source uses the custom grant endpoint (the owner browses other
 * members' home dirs via the grant proxy; those paths don't exist in the owner's
 * standard DAV tree). The davService regex strips only up to 'user_group_admin/'
 * so that node.path includes /{gid}/{memberUid}/... — needed for navigation in
 * the parent 'uga-grants' view where getContents parses /{gid} from path[0].
 */
function resultToGrantNode(node, base, gid, isOwner) {
	const fileBase   = isOwner ? base : memberSourceBase(gid)
	const davService = isOwner
		? /remote\.php\/user_group_admin\//
		: /remote\.php\/(web)?dav/

	const userId      = getCurrentUser()?.uid
	const props       = node.props ?? {}
	const id          = props.fileid ? Number(props.fileid) : 0
	const permissions = parsePermissions(props.permissions ?? '')
	const mtime       = new Date(Date.parse(node.lastmod))
	const crtime      = props.creationdate ? new Date(Date.parse(props.creationdate)) : undefined

	const nodeData = {
		id,
		source:      fileBase + node.filename,
		mtime:       !isNaN(mtime.getTime()) && mtime.getTime() !== 0 ? mtime : undefined,
		crtime:      crtime && !isNaN(crtime.getTime()) ? crtime : undefined,
		mime:        node.mime || 'application/octet-stream',
		displayname: props.displayname !== undefined ? String(props.displayname) : undefined,
		size:        props.size || parseInt(props.getcontentlength || '0'),
		permissions,
		owner:       userId,
		// root = user's files root so node.path = '/.uga_grants/{gid}/file.jpg',
		// which is what the OCS shares/tags APIs expect.
		// getContents strips the /.uga_grants/{gid} prefix before the DAV call.
		root:        isOwner ? '/' : '/files/' + (userId ?? ''),
		attributes:  {
			...node,
			...props,
			hasPreview: props['has-preview'],
		},
	}
	delete nodeData.attributes.props

	return node.type === 'file'
		? new File(nodeData, davService)
		: new Folder(nodeData, davService)
}

async function getGrantContents(gid, path, options, isOwner = false) {
	// Strip stale /.uga_grants/{gid} prefix. decodeURIComponent can throw — keeps try-catch.
	try {
		const decoded  = decodeURIComponent(path || '')
		const grantRoot = '/' + GRANT_DIR + '/' + gid
		if (decoded && decoded.includes(grantRoot)) {
			path = decoded.slice(decoded.indexOf(grantRoot) + grantRoot.length) || '/'
		}
	} catch (e) { /* ignore */ }

	// Owner view must use the custom grant endpoint (owner can't browse members'
	// files via standard DAV).  Member view uses the standard NC DAV path so that
	// PROPFIND returns real oc_filecache fileids — needed for systemtags, shares, etc.
	const base    = isOwner ? grantBaseUrl(gid) : memberDavBase(gid)
	const client  = createClient(base, { headers: { requesttoken: OC.requestToken } })
	const davPath = (!path || path === '/') ? '/' : path

	const resp = await client.getDirectoryContents(davPath, {
		details:     true,
		data:        getDefaultPropfind(),
		includeSelf: true,
		signal:      options?.signal,
	})

	const all      = resp.data
	const rootItem = all.find(f => f.filename === davPath || f.filename === '/') ?? all[0]
	const contents = all.filter(f => f !== rootItem)

	return {
		folder:   resultToGrantNode(rootItem, base, gid, isOwner),
		contents: contents.map(f => resultToGrantNode(f, base, gid, isOwner)),
	}
}

// ── Viewer action for grant folder files ─────────────────────────────────────
//
// OCA.Viewer's built-in action blocks any node whose root doesn't start with
// '/files'. We register a higher-priority action that calls OCA.Viewer.open()
// with fileInfo.source pointing directly at our custom DAV endpoint, which
// the viewer model accepts and uses without hitting the standard files tree.

try {
	registerFileAction({
		id:              'uga-grant-view',
		displayName:     () => t('user_group_admin', 'View'),
		iconSvgInline:   () => EyeSvg,
		default:         DefaultType.DEFAULT,
		order:           -1,
		enabled:         ({ nodes, view }) => {
			if (!view?.id?.startsWith('uga-grant') && view?.id !== 'uga-sponsored') return false
			if (!window.OCA?.Viewer?.mimetypes) return false
			return nodes.length === 1
				&& (nodes[0].permissions & Permission.READ) !== 0
				&& window.OCA.Viewer.mimetypes.includes(nodes[0].mime)
		},
		exec: async ({ nodes }) => {
			const node = nodes[0]
			// Derive the viewer filename from source, not node.path.
			// node.path with root='/' returns /files/{uid}/... (the full path after
			// the DAV service marker), but the viewer expects a path relative to
			// /remote.php/dav/files/{uid}/ so it can list siblings via standard DAV.
			// Compare DECODED paths: URL().pathname percent-encodes some characters
			// (a space in a group name) and not others (an '@' in an account name).
			const uid       = getCurrentUser()?.uid ?? ''
			const davPrefix = '/remote.php/dav/files/' + uid
			let srcPath = new URL(node.source).pathname
			try { srcPath = decodeURIComponent(srcPath) } catch (e) { /* keep as is */ }
			const filename  = srcPath.includes(davPrefix)
				? srcPath.slice(srcPath.indexOf(davPrefix) + davPrefix.length) || '/'
				: node.path || '/'
			window.OCA.Viewer.open({
				fileInfo: {
					fileid:      node.fileid,
					source:      node.source,
					filename,
					basename:    node.basename,
					mime:        node.mime,
					size:        node.size,
					permissions: node.attributes?.permissions || 'RGDNVCK',
				},
			})
			return null
		},
	})
} catch (e) {
	console.error('[user_group_admin] Failed to register grant viewer action', e)
}

// The top-level "Grants" list shows one synthetic Folder per group, with
// fileid 0 (there's no single real file behind a group). NC's default
// folder-open routes by fileid, so clicking one navigates to /f/0 → nothing →
// /apps/files/. Provide a default action for these (PARENT_ID view, falsy
// fileid) that navigates into the group by dir instead. Real grant subfolders
// (non-zero fileid) keep NC's normal open behaviour.
try {
	registerFileAction({
		id:            'uga-grant-open-group',
		displayName:   () => t('user_group_admin', 'Open'),
		iconSvgInline: () => FolderSvg,
		default:       DefaultType.DEFAULT,
		order:         -10,
		enabled:       ({ nodes, view }) => view?.id === PARENT_ID
			&& nodes.length === 1
			&& nodes[0].type === 'folder'
			&& !nodes[0].fileid,
		exec: async ({ nodes }) => {
			if (window.OCP?.Files?.Router) {
				window.OCP.Files.Router.goToRoute(null, { view: PARENT_ID }, { dir: '/' + nodes[0].basename })
			}
			return null
		},
	})
} catch (e) {
	console.error('[user_group_admin] Failed to register grant open-group action', e)
}

// ── Navigation registration ───────────────────────────────────────────────────

const Navigation       = getNavigation()
const GROUPS_CACHE_KEY = 'uga_grant_groups_v1'
let   grantGroups      = []

// "Move or copy to grant/home…" (see grant-transfer.js) — reads the live grant list.
try {
	registerGrantTransferAction(() => grantGroups)
} catch (e) {
	console.error('[user_group_admin] Failed to register grant transfer action', e)
}

function registerGroupView(group) {
	// The Grants view is the MEMBER surface — always the user's own folder.
	// The owner's overview of members' folders is the separate
	// "Sponsored folders" view (2026-08-25); the old owner-mode branch here
	// pointed at the legacy node-local endpoint and listed phantom member dirs.
	const isOwner  = getCurrentUser()?.uid === group.owner
	const grantRoot = '/' + GRANT_DIR + '/' + group.gid
	// Passive transparency note for members: the sponsoring owner can view the
	// folder's contents (via their "Sponsored folders" overview). No share row is
	// shown for this (it's app-managed and can't be unshared) — this caption is
	// the honest signal instead.
	const caption = isOwner
		? (group.description || group.gid)
		: (group.description || group.gid) + ' — ' + t('user_group_admin', 'contents visible to the group owner')
	Navigation.register(new View({
		id:          `uga-grant-${group.gid}`,
		name:        group.gid,
		caption:     caption,
		icon:        FolderSvg,
		order:       0,
		parent:      PARENT_ID,
		// Link sidebar item to parent view URL (/apps/files/uga-grants?dir=/{gid}).
		// FilesNavigation.vue's param-matching then returns THIS child view as the
		// active navigation view (for sidebar highlighting), while the active app
		// view stays 'uga-grants' — so currentNavigationViewId is never undefined
		// even when 'uga-grant-{gid}' is not yet registered on a cold reload.
		params:      { view: PARENT_ID, dir: '/' + group.gid },
		getContents: (path, options) => {
			// Strip stale grantRoot prefix. decodeURIComponent may throw — keeps try-catch.
			try {
				const decoded = decodeURIComponent(path || '')
				if (decoded && decoded.includes(grantRoot)) {
					path = decoded.slice(decoded.indexOf(grantRoot) + grantRoot.length) || '/'
				}
			} catch (e) { /* ignore */ }
			return getGrantContents(group.gid, path || '/', options, false)
		},
	}))
}

Navigation.register(new View({
	id:            PARENT_ID,
	name:          t('user_group_admin', 'Grants'),
	caption:       t('user_group_admin', 'Group storage grants'),
	emptyTitle:    t('user_group_admin', 'No files'),
	emptyCaption:  t('user_group_admin', 'This folder is empty.'),
	icon:          GiftSvg,
	order:         25,
	getContents:   async (path, options) => {
		if (!path || path === '/') {
			// Return synthetic Folder nodes for each grant group
			const origin = window.location.origin + (OC.webroot || '')
			const syntheticRoot = new Folder({
				id:          0,
				source:      origin + '/remote.php/user_group_admin/',
				owner:       OC.currentUser,
				permissions: 1,
				root:        '/',
			})
			const folders = grantGroups.map(g => new Folder({
				id:          0,
				source:      grantBaseUrl(g.gid) + '/',
				owner:       OC.currentUser,
				displayName: g.gid,
				permissions: 31,
				root:        '/',
			}))
			return { folder: syntheticRoot, contents: folders }
		}
		// User navigated into a grant subfolder via the file list — OR core
		// passed a node's own path (e.g. FileEntryMixin.onDrop), which carries
		// the /.uga_grants prefix because member nodes use root=/files/{uid} so
		// OCS shares/tags resolve. Strip that prefix first, otherwise the gid
		// parses as '.uga_grants' and memberDavBase doubles it
		// (.uga_grants/.uga_grants/…), 404-ing every drag&drop.
		let rest = path.replace(/^\//, '')
		if (rest === GRANT_DIR || rest.startsWith(GRANT_DIR + '/')) {
			rest = rest.slice(GRANT_DIR.length).replace(/^\//, '')
		}
		const parts   = rest.split('/')
		const gid     = parts[0]
		const subPath = '/' + parts.slice(1).join('/')
		return getGrantContents(gid, subPath || '/', options, false)
	},
}))

// Seed child views synchronously from localStorage so that reloading a
// bookmarked /apps/files/uga-grant-{gid} URL works before the API responds.
try {
	const cached = JSON.parse(localStorage.getItem(GROUPS_CACHE_KEY) || '[]')
	for (const group of cached) {
		grantGroups.push(group)
		registerGroupView(group)
	}
} catch (e) { /* ignore corrupt cache */ }

// Restore navigation target that was temporarily redirected to 'files' by the
// files-navigation-init.js init script to prevent a crash in NC core's
// FilesNavigationListItem.vue on cold reload with a uga-grant* URL.
;(function restorePendingNavigation() {
	const raw = sessionStorage.getItem('__uga_pending')
	if (!raw) return
	let targetDir
	let targetView = PARENT_ID
	try {
		const { view, dir } = JSON.parse(raw)
		targetDir = dir
		if (view === 'uga-sponsored') {
			targetView = view
		} else if (view !== PARENT_ID) {
			// uga-grant-{gid} → convert to parent view path /{gid}/{subpath}
			const gid = view.replace(/^uga-grant-/, '')
			targetDir = dir === '/' ? '/' + gid : '/' + gid + dir
		}
	} catch (e) {
		sessionStorage.removeItem('__uga_pending')
		return
	}
	// The router may not be mounted yet on a cold reload; poll for it (up to
	// ~3s) so the restore reliably fires instead of silently dropping — that
	// drop was what left the raw '.uga_grants' breadcrumb visible.
	let tries = 0
	// The sponsored view appears only once registered (cached flag or probe).
	const viewReady = () => targetView === PARENT_ID
		|| (getNavigation().views ?? []).some(v => v.id === targetView)
	const tick = () => {
		if (window.OCP?.Files?.Router && viewReady()) {
			sessionStorage.removeItem('__uga_pending')
			try {
				window.OCP.Files.Router.goToRoute(null, { view: targetView }, { dir: targetDir })
			} catch (e) { /* ignore */ }
		} else if (tries++ < 50) {
			setTimeout(tick, 100)
		} else {
			sessionStorage.removeItem('__uga_pending')
		}
	}
	tick()
})()

// Redirect old /apps/files/uga-grant-{gid}[/fileid][?dir=sub] URLs to the parent
// view URL scheme (/apps/files/uga-grants?dir=/{gid}[/sub]). This preserves the
// subpath so deep links survive the redirect. Triggers Vue Router navigation so
// FilesNavigation.vue re-evaluates currentNavigationViewId with the always-
// registered parent view — resolving any initial render error caused by the child
// view not being registered on a first-ever cold reload.
;(function redirectLegacyGrantUrl() {
	try {
		// Match uga-grant-{gid} with an optional /fileid segment after it
		const m = window.location.pathname.match(/\/apps\/files\/uga-grant-([^/?#/]+)/)
		if (!m || !window.OCP?.Files?.Router) return
		const gid = decodeURIComponent(m[1])
		const queryDir = new URLSearchParams(window.location.search).get('dir') || '/'
		// Prepend /{gid} to the old ?dir= subpath so the parent view gets the full path
		const newDir = queryDir === '/' ? '/' + gid : '/' + gid + queryDir
		// Route without fileid — including a real fileid causes NC to resolve it in the
		// standard files tree and redirect away from the grant view on reload.
		window.OCP.Files.Router.goToRoute(null, { view: PARENT_ID }, { dir: newDir })
	} catch (e) { /* ignore */ }
})()

// ── "Sponsored folders" — the owner's read-only overview (old binoculars) ─────
//
// Registered under the core Files "Shares" section, and ONLY when the user
// actually sponsors at least one grant group (a root PROPFIND on the
// /sponsoredfolders endpoint answers that) — no sidebar clutter for everyone
// else. Content is served entirely by the endpoint, which resolves each
// member's folder through the parked system-share mount → works cross-silo.

const SPONSORED_ID = 'uga-sponsored'

function sponsoredBase() {
	return window.location.origin + (OC.webroot || '') + '/remote.php/sponsoredfolders'
}

// The Files app only accepts a non-root folder that has a file id. The group
// level of this tree is synthetic (no file id), so give such folders a stable
// made-up id derived from their path, far above real file ids.
function syntheticId(path) {
	let h = 0
	for (const c of path) {
		h = (Math.imul(h, 31) + c.codePointAt(0)) >>> 0
	}
	return 2 ** 52 + h
}

function resultToSponsoredNode(node) {
	const props = node.props ?? {}
	const mtime = new Date(Date.parse(node.lastmod))
	const data = {
		id:          props.fileid ? Number(props.fileid) : (node.type === 'file' ? 0 : syntheticId(node.filename)),
		source:      sponsoredBase() + node.filename,
		mtime:       !isNaN(mtime.getTime()) && mtime.getTime() !== 0 ? mtime : undefined,
		mime:        node.mime || 'application/octet-stream',
		size:        props.size || parseInt(props.getcontentlength || '0'),
		permissions: Permission.READ, // the overview is read-only by design
		owner:       getCurrentUser()?.uid ?? null,
		root:        '/',
		attributes:  { ...node, ...props },
	}
	delete data.attributes.props
	return node.type === 'file'
		? new File(data, /remote\.php\/sponsoredfolders/)
		: new Folder(data, /remote\.php\/sponsoredfolders/)
}

async function getSponsoredContents(path, options) {
	guardForeignActions()
	const client  = createClient(sponsoredBase(), { headers: { requesttoken: OC.requestToken } })
	const davPath = (!path || path === '/') ? '/' : path
	const list = async (p) => (await client.getDirectoryContents(p, {
		details:     true,
		includeSelf: true,
		signal:      options?.signal,
	})).data
	const all      = await list(davPath)
	const rootItem = all.find(f => f.filename === davPath || f.filename === '/') ?? all[0]
	return {
		folder:   resultToSponsoredNode(rootItem),
		contents: all.filter(f => f !== rootItem).map(f => resultToSponsoredNode(f)),
	}
}

// Actions of other apps that cannot work on these read-only overview nodes (the
// node's owner is not the member who owns the file): hide them here instead of
// letting them fail with a generic error.
const FOREIGN_ACTIONS_HIDDEN_IN_SPONSORED = ['dicomviewer']
function guardForeignActions() {
	try {
		for (const action of getFileActions()) {
			if (!FOREIGN_ACTIONS_HIDDEN_IN_SPONSORED.includes(action.id) || action.__ugaGuarded) {
				continue
			}
			const enabled = action.enabled
			action.enabled = (ctx) => (ctx?.view?.id === SPONSORED_ID
				|| (ctx?.nodes ?? []).some(n => !n.fileid || n.fileid >= 2 ** 52))
				? false
				: (enabled ? enabled.call(action, ctx) : true)
			action.__ugaGuarded = true
		}
	} catch (e) {
		console.error('[user_group_admin] Failed to guard file actions', e)
	}
}

// Synthetic gid/member rows carry fileid 0 → give them a default open action
// navigating by dir (same trick as the grants view).
try {
	registerFileAction({
		id:            'uga-sponsored-open',
		displayName:   () => t('user_group_admin', 'Open'),
		iconSvgInline: () => FolderSvg,
		default:       DefaultType.DEFAULT,
		order:         -10,
		enabled:       ({ nodes, view }) => view?.id === SPONSORED_ID
			&& nodes.length === 1
			&& nodes[0].type === 'folder'
			&& !nodes[0].fileid,
		exec: async ({ nodes }) => {
			if (window.OCP?.Files?.Router) {
				window.OCP.Files.Router.goToRoute(null, { view: SPONSORED_ID }, { dir: nodes[0].path })
			}
			return null
		},
	})
} catch (e) {
	console.error('[user_group_admin] Failed to register sponsored open action', e)
}

;(() => {
	// Registered synchronously when the last visit found sponsored folders (cached
	// in localStorage), like the grant views: on a reload of this view's address
	// the Files app looks the view up at once, and a view that only appears after
	// the probe below leaves it without a current view ("m.value is undefined" in
	// FilesNavigationListItem). The probe then adds or removes the entry.
	const CACHE_KEY = 'uga_sponsors_v1'
	const view = new View({
		id:            SPONSORED_ID,
		name:          t('user_group_admin', 'Sponsored folders'),
		caption:       t('user_group_admin', 'Grant folders you sponsor (read-only)'),
		// only registered when something is sponsored: an empty listing is a
		// member's (sub)folder, never the view itself
		emptyTitle:    t('user_group_admin', 'No files'),
		emptyCaption:  t('user_group_admin', 'This folder is empty.'),
		icon:          BinocularsSvg,
		order:         50,
		parent:        'shareoverview', // files_sharing's Shares section (sharesViewId)
		getContents:   getSponsoredContents,
	})
	let registered = false
	const register = () => {
		if (!registered) {
			Navigation.register(view)
			registered = true
		}
	}
	try {
		if (localStorage.getItem(CACHE_KEY) === '1') {
			register()
		}
	} catch (e) { /* no storage: wait for the probe */ }

	;(async () => {
		try {
			const client = createClient(sponsoredBase(), { headers: { requesttoken: OC.requestToken } })
			const roots = await client.getDirectoryContents('/', { details: true })
			const sponsors = (roots.data ?? []).length > 0
			try {
				localStorage.setItem(CACHE_KEY, sponsors ? '1' : '0')
			} catch (e) { /* ignore */ }
			if (sponsors) {
				register()
			} else if (registered) {
				Navigation.remove(SPONSORED_ID)
				registered = false
			}
		} catch (e) {
			console.error('[user_group_admin] Failed to probe sponsored folders', e)
		}
	})()
})()

// Load grant groups from API, refresh cache, and register any newly added groups
;(async () => {
	try {
		const { data } = await axios.get(`${OCS}/groups`, {
			headers: { 'OCS-APIREQUEST': 'true' },
		})
		const fresh = (data.ocs?.data ?? []).filter(g => g.storage_grant && g.storage_grant !== '')
		localStorage.setItem(GROUPS_CACHE_KEY, JSON.stringify(fresh))

		const registered = new Set(grantGroups.map(g => g.gid))
		grantGroups = fresh

		for (const group of fresh) {
			if (!registered.has(group.gid)) {
				registerGroupView(group)
			}
		}
	} catch (e) {
		console.error('[user_group_admin] Failed to load grant groups', e)
	}
})()
