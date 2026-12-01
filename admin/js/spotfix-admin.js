(function($) {
	'use strict';

	$(document).ready(function() {
		// Check status link handler
		$('#spotfix-check-status').on('click', function(e) {
			e.preventDefault();
			
			let link = $(this);
			let statusIndicator = $('.spotfix-status-indicator');
			let errorMessage = $('.spotfix-error-message');
			
			if (link.hasClass('checking')) {
				return false;
			}
			
			link.addClass('checking').text('Checking...');
			
			$.ajax({
				url: spotfixAdmin.ajaxUrl,
				type: 'POST',
				data: {
					action: 'spotfix_check_status',
					nonce: spotfixAdmin.nonce
				},
				success: function(response) {
					if (response.success) {
						let status = response.data.status;
						let error = response.data.error || '';
						
						// Update status indicator
						statusIndicator
							.removeClass('status-online status-offline')
							.addClass('status-' + status);
						
						statusIndicator.find('strong').text('Spotfix is ' + status);
						
						// Update error message
						if (status === 'offline' && error) {
							let newError = $('<p class="spotfix-error-message"></p>').text(error);
							statusIndicator.after(newError);
						} else {
							errorMessage.remove();
						}
					} else {
						alert('Error checking status: ' + (response.data.message || 'Unknown error'));
					}
				},
				error: function() {
					alert('Failed to check status. Please try again.');
				},
				complete: function() {
					link.removeClass('checking').text('Check Status');
				}
			});
		});

		const setupButton = $('#spotfix-create-account');
		const signIn = $('#spotfix-existing-account');
		const passwordInput = $('#spotfix-setup-password');
		const setupSpinner = $('#spotfix-create-spinner');
		const setupMessage = $('#spotfix-setup-message');

		function showSetupMessage(text, status) {
			const notice = $('<div>').addClass('notice inline notice-' + status);
			notice.append($('<p>').text(text));
			setupMessage.empty().append(notice);
		}

		passwordInput.on('keydown', function(event) {
			if (event.key === 'Enter') {
				event.preventDefault();
				setupButton.trigger('click');
			}
		});

		setupButton.on('click', function() {
			if (setupButton.prop('disabled')) {
				return;
			}

			const requestData = {
				action: 'spotfix_create_account',
				nonce: spotfixAdmin.nonceCreateAccount
			};
			if (signIn.is(':visible') && passwordInput.val()) {
				requestData.password = passwordInput.val();
			}
			setupButton.prop('disabled', true);
			passwordInput.prop('disabled', true).val('');
			setupSpinner.addClass('is-active');
			setupMessage.empty();

			let completed = false;
			$.ajax({
				url: spotfixAdmin.ajaxUrl,
				type: 'POST',
				data: requestData,
				success: function(response) {
					if (response.success) {
						completed = true;
						showSetupMessage(response.data.message, 'success');
						window.location.reload();
					} else if (response.data?.code === 'sign_in_required') {
						signIn.prop('hidden', false);
						showSetupMessage(response.data.error, 'info');
					} else {
						showSetupMessage(response.data?.error || spotfixAdmin.setupError, 'error');
					}
				},
				error: function() {
					showSetupMessage(spotfixAdmin.setupError, 'error');
				},
				complete: function() {
					setupSpinner.removeClass('is-active');
					if (!completed) {
						setupButton.prop('disabled', false);
						passwordInput.prop('disabled', false);
						if (signIn.is(':visible')) {
							passwordInput.trigger('focus');
						}
					}
				}
			});
		});
	});
})(jQuery);
