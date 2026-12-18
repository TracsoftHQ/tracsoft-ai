( function () {
	function ewpaAdminInit() {
	/* ── Tab navigation ─────────────────────────────────────────────── */
	var tabBtns   = document.querySelectorAll( '.ewpa-tab-btn' );
	var tabPanels = document.querySelectorAll( '.ewpa-tab-panel' );

	function activateTab( tabId ) {
		tabBtns.forEach( function ( btn ) {
			var active = btn.getAttribute( 'data-tab' ) === tabId;
			btn.classList.toggle( 'is-active', active );
			btn.classList.toggle( 'nav-tab-active', active );
		} );
		tabPanels.forEach( function ( panel ) {
			panel.classList.toggle( 'is-active', panel.id === 'ewpa-tab-' + tabId );
		} );
		history.replaceState( null, '', '#' + tabId );
	}

	tabBtns.forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			activateTab( btn.getAttribute( 'data-tab' ) );
		} );
	} );

	// Restore from URL hash, query param, or default to first tab.
	( function initTab() {
		var hash   = window.location.hash.replace( '#', '' );
		var params = new URLSearchParams( window.location.search );
		var tab    = ( hash && document.getElementById( 'ewpa-tab-' + hash ) )
			? hash
			: ( params.get( 'ewpa_tab' ) || 'connection' );
		activateTab( tab );
	} )();

	/* ── Activity Log: clear buttons ────────────────────────────────── */
	document.querySelectorAll( '.ewpa-clear-logs' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var userId = btn.getAttribute( 'data-user' );
			var msg    = userId === '0'
				? ewpaAdmin.i18n.confirmClearAll
				: ewpaAdmin.i18n.confirmClearUser;

			if ( ! confirm( msg ) ) return;
			btn.disabled = true;

			var xhr = new XMLHttpRequest();
			xhr.open( 'POST', ewpaAdmin.ajaxUrl, true );
			xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );
			xhr.onload = function () {
				if ( xhr.status === 200 ) {
					var res = JSON.parse( xhr.responseText );
					if ( res.success ) {
						location.reload();
					} else {
						alert( ( res.data && res.data.message ) || 'Error' );
						btn.disabled = false;
					}
				}
			};
			xhr.send( 'action=ewpa_clear_logs&nonce=' + ewpaAdmin.logsNonce + '&user_id=' + userId );
		} );
	} );

	/* ── Abilities Toggles ──────────────────────────────────────────── */
	var checkboxes    = document.querySelectorAll( '.ewpa-ability-check' );
	var sectionChecks = document.querySelectorAll( '.ewpa-section-check' );
	var enableAll     = document.getElementById( 'ewpa-enable-all' );
	var disableAll    = document.getElementById( 'ewpa-disable-all' );
	var countEl       = document.getElementById( 'ewpa-enabled-count' );
	var totalEl       = document.getElementById( 'ewpa-total-count' );

	if ( totalEl ) totalEl.textContent = checkboxes.length;

	function updateCount() {
		var count = 0;
		checkboxes.forEach( function ( cb ) { if ( cb.checked ) count++; } );
		if ( countEl ) countEl.textContent = count;
		sectionChecks.forEach( function ( sc ) { updateSectionCount( sc.getAttribute( 'data-section' ) ); } );
	}

	function updateSectionCount( section ) {
		var counter = document.querySelector( '.ewpa-section-count[data-section="' + section + '"]' );
		if ( ! counter ) return;
		var items   = document.querySelectorAll( '.ewpa-ability-check[data-section="' + section + '"]' );
		var enabled = 0;
		items.forEach( function ( cb ) { if ( cb.checked ) enabled++; } );
		counter.textContent = enabled + '/' + items.length;
		counter.classList.toggle( 'is-none', 0 === enabled );
		counter.classList.toggle( 'is-all', enabled === items.length );
		if ( ewpaAdmin.i18n.sectionCount ) {
			counter.title = ewpaAdmin.i18n.sectionCount.replace( '%1$d', enabled ).replace( '%2$d', items.length );
		}
	}

	function updateSectionCheck( section ) {
		var items     = document.querySelectorAll( '.ewpa-ability-check[data-section="' + section + '"]' );
		var sectionCb = document.querySelector( '.ewpa-section-check[data-section="' + section + '"]' );
		if ( ! sectionCb ) return;
		var allChecked = true;
		items.forEach( function ( cb ) { if ( ! cb.checked ) allChecked = false; } );
		sectionCb.checked = allChecked;
	}

	checkboxes.forEach( function ( cb ) {
		cb.addEventListener( 'change', function () {
			updateCount();
			updateSectionCheck( this.getAttribute( 'data-section' ) );
		} );
	} );

	sectionChecks.forEach( function ( sc ) {
		sc.addEventListener( 'change', function () {
			var section = this.getAttribute( 'data-section' );
			var checked = this.checked;
			document.querySelectorAll( '.ewpa-ability-check[data-section="' + section + '"]' ).forEach( function ( cb ) {
				cb.checked = checked;
			} );
			updateCount();
		} );
	} );

	if ( enableAll ) {
		enableAll.addEventListener( 'click', function () {
			checkboxes.forEach( function ( cb ) { cb.checked = true; } );
			sectionChecks.forEach( function ( sc ) { sc.checked = true; } );
			updateCount();
		} );
	}
	if ( disableAll ) {
		disableAll.addEventListener( 'click', function () {
			checkboxes.forEach( function ( cb ) { cb.checked = false; } );
			sectionChecks.forEach( function ( sc ) { sc.checked = false; } );
			updateCount();
		} );
	}

	updateCount();
	sectionChecks.forEach( function ( sc ) { updateSectionCheck( sc.getAttribute( 'data-section' ) ); } );

	/* ── Collapsible ability sections ───────────────────────────────── */
	// Sections start collapsed; the ones a viewer opens are remembered in
	// this browser only. Without JavaScript every section stays open.
	var expandedKey = 'ewpaExpandedSections';
	var expanded    = [];
	try {
		expanded = JSON.parse( window.localStorage.getItem( expandedKey ) || '[]' );
		if ( ! Array.isArray( expanded ) ) expanded = [];
	} catch ( err ) {
		expanded = [];
	}

	function setExpanded( sectionEl, open ) {
		sectionEl.classList.toggle( 'is-collapsed', ! open );
		var btn = sectionEl.querySelector( '.ewpa-section-expand' );
		if ( btn ) btn.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
	}

	function saveExpanded() {
		try {
			window.localStorage.setItem( expandedKey, JSON.stringify( expanded ) );
		} catch ( err ) {
			// Storage unavailable (private mode, blocked site data): state is not kept.
		}
	}

	function toggleSection( sectionEl ) {
		var key  = sectionEl.getAttribute( 'data-section' );
		var open = sectionEl.classList.contains( 'is-collapsed' );
		setExpanded( sectionEl, open );
		expanded = expanded.filter( function ( k ) { return k !== key; } );
		if ( open ) expanded.push( key );
		saveExpanded();
	}

	document.querySelectorAll( '.ewpa-collapsible' ).forEach( function ( sectionEl ) {
		setExpanded( sectionEl, -1 !== expanded.indexOf( sectionEl.getAttribute( 'data-section' ) ) );

		sectionEl.querySelector( '.ewpa-section-header' ).addEventListener( 'click', function ( e ) {
			// The "All" checkbox keeps its own behavior.
			if ( e.target.closest( '.ewpa-section-toggle' ) ) return;
			toggleSection( sectionEl );
		} );
	} );
	} // end ewpaAdminInit

	// Run now if DOM is ready, otherwise wait — handles defer/async/bundled scripts.
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', ewpaAdminInit );
	} else {
		ewpaAdminInit();
	}
} )();
