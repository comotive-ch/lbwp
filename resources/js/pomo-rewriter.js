Pomo = {
  /**
   * Initialize the Pomo object
   */
  initialize : function (){
    this.setupStringSearch();
    this.bindDeleteButtons();
  },

  /**
   * Setup the pomo string search
   */
  setupStringSearch : function (){
    var searchForm = jQuery('#pomo-rewriter-form');
    var searchField = searchForm.find('#pomo-search');
    var typing;

    // Prevent submit on enter press
    searchForm.keydown(function(e){
      if(e.keyCode === 13){
        e.preventDefault();
      }
    });

    // Do the search
    searchField.keyup(function(){
      jQuery('.search-results').empty();
      clearTimeout(typing);

      typing = setTimeout(function(){
        var val = searchField.val();
        if(val !== '') {
          Pomo.doSearch(val);
        }
      }, 2000);
    });
  },

  /**
   * Run the AJAX search
   * @param search string the search input value
   */
  doSearch : function(search){
    var resContainer = jQuery('.search-results');
    var ajaxData = {
      action : 'searchTranslations',
      searched : search
    }

    jQuery.ajax({
      url: '/wp-admin/admin-ajax.php',
      data: ajaxData,
      type: 'POST',
      success: function (resp) {
        // The server escaped the results, the "no results" message must not inject the raw search term
        resContainer.empty();
        if (resp.length === 0) {
          resContainer.append(jQuery('<p>').text('Es wurden keine Resultate für ' + search + ' gefunden.'));
        } else {
          resContainer.html(resp.join(''));
        }
        Pomo.bindOverrideAddButtons();
      }
    });
  },

  /**
   * Bind the click event to the "add override" buttons
   */
  bindOverrideAddButtons : function(){
    var btns = jQuery('.add-override');
    jQuery.each(btns, function(){
      var btn = jQuery(this);
      btn.click(function(){
        var data = JSON.parse(btn.attr('data-override'));
        var inputName = 'pomo-override[' + data[0] + ']';
        // Build the row with DOM nodes, the data comes from a remote file and must never be inserted as html
        var row = jQuery('<tr>');
        row.append(jQuery('<td>').text(data[1]));
        row.append(jQuery('<td>').text(data[2]));
        row.append(jQuery('<td>').text(data[0]));
        row.append(jQuery('<td>').append(
          jQuery('<input type="text">').attr('name', inputName + '[string]').val('')
        ));
        row.append(jQuery('<input type="hidden">').attr('name', inputName + '[key]').val(data[0]));
        row.append(jQuery('<td>').append(jQuery('<div class="delete-button"></div>')));

        jQuery('.search-results').empty();
        jQuery('#pomo-rewriter-form table tbody').prepend(row);

        Pomo.bindDeleteButtons();
      });
    });
  },

  /**
   * Bind the delete buttons
   */
  bindDeleteButtons : function(){
    var dBtns = jQuery('.delete-button');
    jQuery.each(dBtns, function(){
      var btn = jQuery(this);
      btn.unbind('click');
      btn.click(function(){
        btn.closest('tr').remove();
      });
    });
  }
}

/**
 * Initialize on loaded
 */
jQuery(function() {
  Pomo.initialize();
});