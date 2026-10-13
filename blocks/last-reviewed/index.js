(function () {
	var blocks = wp.blocks;
	var element = wp.element;
	var editor = wp.blockEditor || wp.editor;
	var components = wp.components;
	var i18n = wp.i18n;
	var ServerSideRender = wp.serverSideRender || components.ServerSideRender;
	if ( ! blocks || ! blocks.registerBlockType ) {
		return;
	}
	if ( ! element || ! element.createElement ) {
		return;
	}
	var createElement = element.createElement;
	var Fragment = element.Fragment;
	var InspectorControls = editor && editor.InspectorControls;
	var PanelBody = components && components.PanelBody;
	var ToggleControl = components && components.ToggleControl;
	var __ = i18n.__;

	/**
	 * Block edit component with a server-side preview.
	 */
	function Edit( props ) {
		var attributes = props.attributes;
		var setAttributes = props.setAttributes;
		var showReviewer = true;
		if ( typeof attributes.showReviewer === 'boolean' ) {
			showReviewer = attributes.showReviewer;
		}
		function onToggle( value ) {
			setAttributes( { showReviewer: value } );
		}
		var preview = null;
		if ( ServerSideRender ) {
			preview = createElement( ServerSideRender, { block: 'aipluginfactory/last-reviewed', attributes: attributes } );
		} else {
			preview = createElement( 'p', null, __( 'Last reviewed', 'evosolve-content-review' ) );
		}
		var inspector = null;
		if ( InspectorControls && PanelBody && ToggleControl ) {
			inspector = createElement(
				InspectorControls,
				null,
				createElement(
					PanelBody,
					{ title: __( 'Settings', 'evosolve-content-review' ) },
					createElement( ToggleControl, {
						label: __( 'Show reviewer', 'evosolve-content-review' ),
						checked: showReviewer,
						onChange: onToggle
					} )
				)
			);
		}
		return createElement( Fragment, null, inspector, preview );
	}

	/**
	 * Dynamic block: rendering happens on the server.
	 */
	function save() {
		return null;
	}

	blocks.registerBlockType( 'aipluginfactory/last-reviewed', { edit: Edit, save: save } );
})();
