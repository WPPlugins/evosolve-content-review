(function () {
	var config = window.aipluginfactoryCrEditor || {};
	var postId = parseInt( config.postId, 10 );
	if ( ! postId ) {
		return;
	}
	var basePath = '/aipluginfactory-content-review/v1/posts/' + postId;
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;

	/**
	 * Leading symbol for a status key, so status never relies on colour alone.
	 */
	function statusIcon( status ) {
		if ( status === 'overdue' ) {
			return '⚠︎';
		}
		if ( status === 'due_soon' ) {
			return '●';
		}
		if ( status === 'scheduled' ) {
			return '○';
		}
		return '–';
	}

	/**
	 * Fixed outcome choices for the review form.
	 */
	function outcomeOptions() {
		return [
			{ value: 'ok', label: __( 'No changes needed', 'evosolve-content-review' ) },
			{ value: 'updated', label: __( 'Content updated', 'evosolve-content-review' ) },
			{ value: 'follow_up', label: __( 'Needs follow-up', 'evosolve-content-review' ) }
		];
	}

	/**
	 * Whether an apiFetch failure is a version or content conflict.
	 */
	function isConflict( err ) {
		if ( ! err || ! err.data ) {
			return false;
		}
		return err.data.status === 409;
	}

	/**
	 * Readable message from an apiFetch failure.
	 */
	function errorMessage( err ) {
		if ( err && err.message ) {
			return err.message;
		}
		return __( 'Something went wrong. Please try again.', 'evosolve-content-review' );
	}

	/**
	 * Sidebar panel: status summary, review form and schedule form.
	 */
	function ContentReviewPanel() {
		var Panel = wp.editor.PluginDocumentSettingPanel || wp.editPost.PluginDocumentSettingPanel;
		var summaryState = useState( null );
		var loadingState = useState( true );
		var loadErrorState = useState( '' );
		var outcomeState = useState( 'ok' );
		var noteState = useState( '' );
		var nextDueState = useState( '' );
		var savingState = useState( false );
		var showScheduleState = useState( false );
		var schedOwnerState = useState( '0' );
		var schedIntervalState = useState( '-1' );
		var schedDueState = useState( '' );
		var schedNoteState = useState( '' );
		var savingScheduleState = useState( false );
		var summary = summaryState[0];
		var setSummary = summaryState[1];
		var loading = loadingState[0];
		var setLoading = loadingState[1];
		var loadError = loadErrorState[0];
		var setLoadError = loadErrorState[1];
		var outcome = outcomeState[0];
		var setOutcome = outcomeState[1];
		var note = noteState[0];
		var setNote = noteState[1];
		var nextDue = nextDueState[0];
		var setNextDue = nextDueState[1];
		var saving = savingState[0];
		var setSaving = savingState[1];
		var showSchedule = showScheduleState[0];
		var setShowSchedule = showScheduleState[1];
		var schedOwner = schedOwnerState[0];
		var setSchedOwner = schedOwnerState[1];
		var schedInterval = schedIntervalState[0];
		var setSchedInterval = schedIntervalState[1];
		var schedDue = schedDueState[0];
		var setSchedDue = schedDueState[1];
		var schedNote = schedNoteState[0];
		var setSchedNote = schedNoteState[1];
		var savingSchedule = savingScheduleState[0];
		var setSavingSchedule = savingScheduleState[1];

		function notices() {
			return wp.data.dispatch( 'core/notices' );
		}

		function applyScheduleDefaults( data ) {
			setSchedOwner( String( data.owner.id ) );
			setSchedInterval( String( data.interval.explicit ) );
			setSchedDue( data.due_override || '' );
			setSchedNote( data.note || '' );
		}

		function loadSummary() {
			setLoading( true );
			setLoadError( '' );
			wp.apiFetch( { path: basePath } ).then(
				function ( data ) {
					setSummary( data );
					setLoading( false );
					applyScheduleDefaults( data );
				},
				function ( err ) {
					setLoading( false );
					setLoadError( errorMessage( err ) );
				}
			);
		}

		useEffect( function () {
			loadSummary();
		}, [] );

		function handleSubmitError( err ) {
			notices().createErrorNotice( errorMessage( err ) );
			if ( isConflict( err ) ) {
				loadSummary();
			}
		}

		function submitReview() {
			if ( ! summary || saving ) {
				return;
			}
			setSaving( true );
			wp.apiFetch( {
				path: basePath + '/review',
				method: 'POST',
				data: {
					outcome: outcome,
					note: note,
					next_due: nextDue,
					version: summary.version,
					expected_hash: summary.hash
				}
			} ).then(
				function ( data ) {
					setSaving( false );
					setSummary( data );
					setNote( '' );
					setNextDue( '' );
					applyScheduleDefaults( data );
					notices().createSuccessNotice( __( 'Review recorded.', 'evosolve-content-review' ), { type: 'snackbar' } );
				},
				function ( err ) {
					setSaving( false );
					handleSubmitError( err );
				}
			);
		}

		function submitSchedule() {
			if ( ! summary || savingSchedule ) {
				return;
			}
			var ownerId = parseInt( schedOwner, 10 );
			if ( isNaN( ownerId ) || ownerId < 0 ) {
				ownerId = 0;
			}
			var intervalValue = parseInt( schedInterval, 10 );
			if ( isNaN( intervalValue ) ) {
				intervalValue = summary.interval.explicit;
			}
			setSavingSchedule( true );
			wp.apiFetch( {
				path: basePath + '/schedule',
				method: 'POST',
				data: {
					owner: ownerId,
					interval: intervalValue,
					due_override: schedDue,
					note: schedNote,
					version: summary.version
				}
			} ).then(
				function ( data ) {
					setSavingSchedule( false );
					setSummary( data );
					applyScheduleDefaults( data );
					notices().createSuccessNotice( __( 'Schedule updated.', 'evosolve-content-review' ), { type: 'snackbar' } );
				},
				function ( err ) {
					setSavingSchedule( false );
					handleSubmitError( err );
				}
			);
		}

		function ownerText() {
			if ( summary.owner && summary.owner.name ) {
				return sprintf( __( 'Owner: %s', 'evosolve-content-review' ), summary.owner.name );
			}
			return __( 'Unassigned', 'evosolve-content-review' );
		}

		function dueText() {
			if ( summary.due ) {
				return sprintf( __( 'Next review: %s', 'evosolve-content-review' ), summary.due );
			}
			return __( 'No schedule', 'evosolve-content-review' );
		}

		function lastReviewText() {
			if ( ! summary.reviewed_on ) {
				return __( 'Never reviewed', 'evosolve-content-review' );
			}
			var by = summary.reviewed_by && summary.reviewed_by.name ? summary.reviewed_by.name : '';
			var outcomeLabel = summary.last_outcome && summary.last_outcome.label ? summary.last_outcome.label : '';
			if ( by && outcomeLabel ) {
				return sprintf( __( '%1$s by %2$s · %3$s', 'evosolve-content-review' ), summary.reviewed_on, by, outcomeLabel );
			}
			if ( by ) {
				return sprintf( __( '%1$s by %2$s', 'evosolve-content-review' ), summary.reviewed_on, by );
			}
			return summary.reviewed_on;
		}

		function renderEditedWarning() {
			if ( ! summary.edited ) {
				return null;
			}
			var items = [ __( 'Edited since the last review.', 'evosolve-content-review' ) ];
			if ( summary.compare_url ) {
				items.push( ' ' );
				items.push( el( 'a', { href: summary.compare_url }, __( 'Compare changes', 'evosolve-content-review' ) ) );
			}
			return el( 'p', { className: 'aipluginfactory-cr-warning' }, items );
		}

		function renderReviewForm() {
			return el( 'div', { className: 'aipluginfactory-cr-review-form' },
				el( 'h3', null, __( 'Mark reviewed', 'evosolve-content-review' ) ),
				el( wp.components.SelectControl, {
					label: __( 'Outcome', 'evosolve-content-review' ),
					value: outcome,
					options: outcomeOptions(),
					onChange: setOutcome
				} ),
				el( wp.components.TextareaControl, {
					label: __( 'Note (optional)', 'evosolve-content-review' ),
					value: note,
					onChange: setNote,
					maxLength: 2000,
					help: __( 'Up to 2,000 characters.', 'evosolve-content-review' )
				} ),
				el( wp.components.TextControl, {
					label: __( 'Next review date (optional)', 'evosolve-content-review' ),
					type: 'date',
					value: nextDue,
					onChange: setNextDue
				} ),
				el( wp.components.Button, {
					isPrimary: true,
					isBusy: saving,
					disabled: saving || loading,
					onClick: submitReview
				}, __( 'Record review', 'evosolve-content-review' ) )
			);
		}

		function renderScheduleSection() {
			if ( ! summary.can_manage || ! summary.owners || ! summary.intervals ) {
				return null;
			}
			var ownerSelectOptions = [ { value: '0', label: __( 'No owner', 'evosolve-content-review' ) } ];
			summary.owners.forEach( function ( person ) {
				ownerSelectOptions.push( { value: String( person.id ), label: person.name } );
			} );
			var intervalSelectOptions = [];
			summary.intervals.forEach( function ( choice ) {
				intervalSelectOptions.push( { value: String( choice.value ), label: choice.label } );
			} );
			var fields = null;
			if ( showSchedule ) {
				fields = el( 'div', { className: 'aipluginfactory-cr-schedule-fields' },
					el( wp.components.SelectControl, {
						label: __( 'Owner', 'evosolve-content-review' ),
						value: schedOwner,
						options: ownerSelectOptions,
						onChange: setSchedOwner
					} ),
					el( wp.components.SelectControl, {
						label: __( 'Review interval', 'evosolve-content-review' ),
						value: schedInterval,
						options: intervalSelectOptions,
						onChange: setSchedInterval
					} ),
					el( wp.components.TextControl, {
						label: __( 'Manual review date', 'evosolve-content-review' ),
						type: 'date',
						value: schedDue,
						onChange: setSchedDue,
						help: __( 'Optional. Overrides the regular schedule until cleared.', 'evosolve-content-review' )
					} ),
					el( wp.components.TextareaControl, {
						label: __( 'Standing note', 'evosolve-content-review' ),
						value: schedNote,
						onChange: setSchedNote,
						help: __( 'Shown on the record page.', 'evosolve-content-review' )
					} ),
					el( wp.components.Button, {
						isPrimary: true,
						isBusy: savingSchedule,
						disabled: savingSchedule || loading,
						onClick: submitSchedule
					}, __( 'Save schedule', 'evosolve-content-review' ) )
				);
			}
			return el( 'div', { className: 'aipluginfactory-cr-schedule' },
				el( wp.components.Button, {
					isSecondary: true,
					'aria-expanded': showSchedule,
					onClick: function () {
						setShowSchedule( ! showSchedule );
					}
				}, __( 'Schedule & owner', 'evosolve-content-review' ) ),
				fields
			);
		}

		function renderSummary() {
			return el( 'div', { className: 'aipluginfactory-cr-panel' },
				el( 'p', { className: 'aipluginfactory-cr-status' },
					el( 'span', { 'aria-hidden': 'true' }, statusIcon( summary.status ) + ' ' ),
					summary.status_label
				),
				el( 'p', null, dueText() ),
				el( 'p', null, ownerText() ),
				el( 'p', null, lastReviewText() ),
				renderEditedWarning(),
				el( 'p', null, el( 'a', { href: summary.record_url }, __( 'Open full record', 'evosolve-content-review' ) ) ),
				renderReviewForm(),
				renderScheduleSection()
			);
		}

		if ( ! Panel ) {
			return null;
		}
		var body;
		if ( loading && ! summary ) {
			body = el( wp.components.Spinner, null );
		} else if ( ! summary ) {
			body = el( 'div', null,
				el( wp.components.Notice, { status: 'error', isDismissible: false }, loadError ),
				el( wp.components.Button, { isSecondary: true, onClick: loadSummary }, __( 'Retry', 'evosolve-content-review' ) )
			);
		} else {
			body = renderSummary();
		}
		return el( Panel, {
			name: 'aipluginfactory-cr-panel',
			title: __( 'Content review', 'evosolve-content-review' )
		}, body );
	}

	function render() {
		return el( ContentReviewPanel, null );
	}

	wp.plugins.registerPlugin( 'aipluginfactory-content-review', { render: render } );
} )();
