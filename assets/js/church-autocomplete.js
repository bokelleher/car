/**
 * Church Autocomplete for Gravity Forms
 * 
 * Adds jQuery UI Autocomplete to the Church Affiliation field
 */

jQuery(document).ready(function($) {
    // Find the church affiliation field
    var churchField = $('input[data-church-autocomplete="true"]');
    
    if (churchField.length === 0) {
        // Fallback: try to find by field ID
        var fieldId = carAutocomplete.formId + '_' + carAutocomplete.fieldId;
        churchField = $('#input_' + fieldId);
    }
    
    if (churchField.length === 0) {
        console.log('Church autocomplete: Field not found');
        return;
    }
    
    // Initialize autocomplete
    churchField.autocomplete({
        source: function(request, response) {
            // Add loading indicator
            churchField.addClass('church-autocomplete-loading');
            
            // Make AJAX request
            $.ajax({
                url: carAutocomplete.ajaxurl,
                dataType: 'json',
                data: {
                    action: 'car_search_churches',
                    term: request.term,
                    nonce: carAutocomplete.nonce
                },
                success: function(data) {
                    // Remove loading indicator
                    churchField.removeClass('church-autocomplete-loading');
                    
                    if (data.success && data.data.length > 0) {
                        response(data.data);
                    } else {
                        // No results found
                        response([{
                            label: 'No churches found matching "' + request.term + '"',
                            value: '',
                            disabled: true
                        }]);
                    }
                },
                error: function() {
                    churchField.removeClass('church-autocomplete-loading');
                    response([]);
                }
            });
        },
        minLength: 2, // Start searching after 2 characters
        delay: 300, // Wait 300ms after typing stops
        
        // When user selects from dropdown
        select: function(event, ui) {
            if (ui.item.disabled) {
                return false;
            }
            
            // Set the field value
            $(this).val(ui.item.value);
            
            // Store church ID in a hidden field if needed
            var churchIdField = $('#church_id_' + carAutocomplete.formId);
            if (churchIdField.length > 0) {
                churchIdField.val(ui.item.id);
            }
            
            return false; // Prevent default behavior
        },
        
        // When user focuses on an item
        focus: function(event, ui) {
            if (ui.item.disabled) {
                return false;
            }
            return false; // Prevent value from being inserted while browsing
        },
        
        // Customize rendering
        open: function() {
            $(this).autocomplete('widget').css('z-index', 9999);
        }
    });
    
    // Prevent form submission on Enter while autocomplete is open
    churchField.on('keydown', function(e) {
        if (e.keyCode === 13 && $(this).autocomplete('widget').is(':visible')) {
            e.preventDefault();
            return false;
        }
    });
    
    // Add helpful placeholder
    if (!churchField.attr('placeholder')) {
        churchField.attr('placeholder', 'Start typing your church name...');
    }
    
    // Add description helper text if not present
    var fieldContainer = churchField.closest('.gfield');
    if (fieldContainer.length > 0 && fieldContainer.find('.gfield_description').length === 0) {
        churchField.after('<div class="gfield_description" style="margin-top: 8px; font-size: 12px; color: #666;">Start typing to search for your church</div>');
    }
});