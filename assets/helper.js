/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2026 Poweradmin Development Team
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

function disablePasswordField() {
    const ldap = document.getElementById("ldap");
    const password = document.getElementById("password");

    if (ldap.checked) {
        password.value = '';
    }
    password.disabled = ldap.checked;
}

// Select-all checkboxes follow their rows: indeterminate when only some are ticked
function syncSelectAllState() {
    [['select_zones', 'zone_id[]'], ['select_search_zones', 'zone_id[]'],
     ['select_records', 'record_id[]'], ['select_edit_records', 'record_id[]']].forEach(function (pair) {
        const master = document.getElementById(pair[0]);
        if (!master) return;
        const rows = Array.from(document.getElementsByName(pair[1])).filter(function (cb) { return cb.type === 'checkbox' && !cb.disabled; });
        const checked = rows.filter(function (cb) { return cb.checked; }).length;
        master.checked = rows.length > 0 && checked === rows.length;
        master.indeterminate = checked > 0 && checked < rows.length;
    });
}

document.addEventListener('change', function (event) {
    if (event.target && event.target.type === 'checkbox') {
        syncSelectAllState();
    }
});
window.addEventListener('pageshow', syncSelectAllState);

function toggleZoneCheckboxes() {
    const select_state = document.getElementById("select_zones");
    const checkboxes = document.getElementsByName("zone_id[]");
    for (let index = 0; index < checkboxes.length; index++) {
        checkboxes[index].checked = select_state.checked;
    }
}

function toggleRecordCheckboxes() {
    const select_state = document.getElementById("select_records");
    const checkboxes = document.getElementsByName("record_id[]");
    for (let index = 0; index < checkboxes.length; index++) {
        checkboxes[index].checked = select_state.checked;
    }
    updateDeleteButtonState("delete-records-button", checkboxes);
}

function toggleEditRecordCheckboxes() {
    const select_state = document.getElementById("select_edit_records");
    const checkboxes = document.getElementsByName("record_id[]");
    for (let index = 0; index < checkboxes.length; index++) {
        checkboxes[index].checked = select_state.checked;
    }
    updateDeleteButtonState("delete-selected-records", checkboxes);
    updateEditButtonState(checkboxes);
}

// Editing works on exactly one record, so any other selection count disables it
function updateEditButtonState(checkboxes) {
    const editButton = document.getElementById("edit-selected-record");
    if (!editButton) return;

    let checkedCount = 0;
    for (let i = 0; i < checkboxes.length; i++) {
        if (checkboxes[i].checked) {
            checkedCount++;
        }
    }
    editButton.disabled = checkedCount !== 1;
}

// The row carries its own edit URL so the client never parses a record ID,
// which differ between the SQL and API backends
function editSelectedRecord() {
    const checked = document.querySelector('input[name="record_id[]"]:checked');
    if (checked && checked.dataset.editUrl) {
        window.location.href = checked.dataset.editUrl;
    }
}

// Posts selected row IDs as one field to stay under PHP's max_input_vars limit
function collapseSelectedIds(form, checkboxClass, fieldName) {
    const checked = form.querySelectorAll('.' + checkboxClass + ':checked');
    const ids = [];
    checked.forEach(cb => {
        ids.push(cb.value);
        cb.disabled = true;
    });
    const hidden = document.createElement('input');
    hidden.type = 'hidden';
    hidden.name = fieldName;
    hidden.value = ids.join(',');
    form.appendChild(hidden);
}

function collapseSelectedZones(form, checkboxClass) {
    collapseSelectedIds(form, checkboxClass, 'domain_ids');
}

function updateDeleteButtonState(buttonId, checkboxes) {
    const deleteButton = document.getElementById(buttonId);
    if (!deleteButton) return;
    
    let hasChecked = false;
    for (let i = 0; i < checkboxes.length; i++) {
        if (checkboxes[i].checked) {
            hasChecked = true;
            break;
        }
    }
    deleteButton.disabled = !hasChecked;
}

function toggleSearchZoneCheckboxes() {
    const select_state = document.getElementById("select_search_zones");
    const checkboxes = document.getElementsByName("zone_id[]");
    for (let index = 0; index < checkboxes.length; index++) {
        checkboxes[index].checked = select_state.checked;
    }
    updateDeleteButtonState("delete-zones-button", checkboxes);
}

function zone_sort_by(column) {
    const form = document.search_form;
    const currentSortBy = form.zone_sort_by.value;
    const currentSortDirection = form.zone_sort_by_direction.value;

    if (currentSortBy === column) {
        form.zone_sort_by_direction.value = currentSortDirection === 'ASC' ? 'DESC' : 'ASC';
    } else {
        form.zone_sort_by.value = column;
        form.zone_sort_by_direction.value = 'ASC';
    }

    form.submit();
}

function record_sort_by(column) {
    const form = document.search_form;
    const currentSortBy = form.record_sort_by.value;
    const currentSortDirection = form.record_sort_by_direction.value;

    if (currentSortBy === column) {
        form.record_sort_by_direction.value = currentSortDirection === 'ASC' ? 'DESC' : 'ASC';
    } else {
        form.record_sort_by.value = column;
        form.record_sort_by_direction.value = 'ASC';
    }

    form.submit();
}

function do_search_with_zones_page(zones_page) {
    document.search_form.zones_page.value = zones_page;
    document.getElementsByName("do_search")[0].click();
}

function do_search_with_records_page(records_page) {
    document.search_form.records_page.value = records_page;
    document.getElementsByName("do_search")[0].click();
}

function do_search_with_zones_rows_per_page(rowsPerPage) {
    // Save setting and get value
    rowsPerPage = changeRowsPerPage(rowsPerPage, 'search_zones');
    
    // Update the form's hidden input for rows_per_page
    const form = document.search_form;
    form.zones_rows_per_page.value = rowsPerPage;
    
    // Reset pagination to first page
    form.zones_page.value = 1;
    
    // Submit the form to refresh results
    if (typeof form.submit === 'function') {
        form.submit();
    } else {
        document.getElementsByName("do_search")[0].click();
    }
}

function do_search_with_records_rows_per_page(rowsPerPage) {
    // Save setting and get value
    rowsPerPage = changeRowsPerPage(rowsPerPage, 'search_records');
    
    // Update the form's hidden input for rows_per_page
    const form = document.search_form;
    form.records_rows_per_page.value = rowsPerPage;
    
    // Reset pagination to first page
    form.records_page.value = 1;
    
    // Submit the form to refresh results
    if (typeof form.submit === 'function') {
        form.submit();
    } else {
        document.getElementsByName("do_search")[0].click();
    }
}

const queryState = (() => {
    let previousQuery = '';

    return {
        getPreviousQuery: function() {
            return previousQuery;
        },
        setPreviousQuery: function(value) {
            previousQuery = value;
        }
    };
})();

function checkQueryChange(form) {
    const currentQuery = form.querySelector('input[name="query"]').value;

    if (queryState.getPreviousQuery() !== currentQuery) {
        form.querySelector('input[name="zones_page"]').value = 1;
        form.querySelector('input[name="records_page"]').value = 1;
    }
}

function showPassword(passwordInputId, iconId) {
    const password = document.getElementById(passwordInputId);
    const icon = document.getElementById(iconId);
    const visible = password.type === "password";
    password.type = visible ? "text" : "password";
    icon.classList.toggle("bi-eye-fill");
    icon.classList.toggle("bi-eye-slash-fill");

    const button = icon.closest('button');
    if (button) {
        button.setAttribute('aria-pressed', visible ? 'true' : 'false');
        const label = visible ? button.dataset.hideLabel : button.dataset.showLabel;
        if (label) {
            button.setAttribute('aria-label', label);
            button.setAttribute('title', label);
        }
    }
}
