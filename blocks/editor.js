// The two blocks in the editor. Plain script, no build step: the preview is
// rendered by the server (includes/class-blocks.php), exactly as in the shop.
// Texts come translated from PHP (window.fruityReviewsBlocks).
( function ( blocks, element, serverSideRender, blockEditor, components ) {
	const el = element.createElement;
	const texts = window.fruityReviewsBlocks || {};

	// Shown where the shop shows nothing: on a template without a product,
	// or for a product without reviews.
	const placeholder = ( name ) => () => el( 'p', { className: 'fruity-reviews-placeholder' }, name + ': ' + ( texts.placeholder || '' ) );

	blocks.registerBlockType( 'fruity-reviews/stars', {
		edit: ( props ) => el(
			'div',
			blockEditor.useBlockProps(),
			el( serverSideRender, {
				block: 'fruity-reviews/stars',
				attributes: props.attributes,
				urlQueryArgs: { post_id: props.context.postId || 0 },
				EmptyResponsePlaceholder: placeholder( texts.stars || 'Review stars' ),
			} )
		),
		save: () => null,
	} );

	blocks.registerBlockType( 'fruity-reviews/list', {
		edit: ( props ) => {
			const a = props.attributes;
			return el(
				'div',
				blockEditor.useBlockProps(),
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: texts.settings || 'Settings' },
						el( components.TextControl, { label: texts.heading, help: texts.headingHelp, value: a.heading, onChange: ( heading ) => props.setAttributes( { heading } ) } ),
						el( components.RangeControl, { label: texts.initialCount, min: 1, max: 10, value: a.initialCount, onChange: ( initialCount ) => props.setAttributes( { initialCount } ) } ),
						el( components.ToggleControl, { label: texts.showDistribution, checked: a.showDistribution, onChange: ( showDistribution ) => props.setAttributes( { showDistribution } ) } )
					)
				),
				el( serverSideRender, {
					block: 'fruity-reviews/list',
					attributes: a,
					urlQueryArgs: { post_id: props.context.postId || 0 },
					EmptyResponsePlaceholder: placeholder( texts.list || 'Review list' ),
				} )
			);
		},
		save: () => null,
	} );
} )( window.wp.blocks, window.wp.element, window.wp.serverSideRender, window.wp.blockEditor, window.wp.components );
