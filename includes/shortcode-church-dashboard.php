<?php
/**
 * Church Dashboard Shortcode - Month-Based Version
 *
 * Displays attendance reports for a specific church with filtering, sorting,
 * CSV export, and inline editing. Updated to use monthly reporting instead
 * of daily reports.
 *
 * @package ChurchAttendanceReports
 */

// Enqueue dashboard CSS when shortcode is used
function car_enqueue_dashboard_css() {
    if (is_page() || is_singular()) {
        wp_enqueue_style(
            'car-church-dashboard',
            plugins_url('../assets/css/church-dashboard.css', __FILE__),
            array(),
            '1.2.0'
        );
    }
}
add_action('wp_enqueue_scripts', 'car_enqueue_dashboard_css');

// Register both shortcode names for backward compatibility
add_shortcode('church_dashboard', 'car_church_dashboard_shortcode');
add_shortcode('church_dashboard_reports', 'car_church_dashboard_shortcode');

function car_church_dashboard_shortcode() {
    if (!is_user_logged_in()) {
        return '<p>Please log in to view the dashboard.</p>';
    }

    $user_id        = get_current_user_id();
    $user_church_id = get_user_meta($user_id, 'assigned_church', true);
    $user           = wp_get_current_user();
    $can_edit       = in_array('church_admin', $user->roles) || in_array('district_church_admin', $user->roles) || current_user_can('administrator');

    if (!$user_church_id) {
        return '<p>Error: No church assigned to your account.</p>';
    }

    // Get the church name
    $church_term = get_term($user_church_id, 'church');
    $church_name = $church_term && !is_wp_error($church_term) ? $church_term->name : 'Unknown Church';

    // Check for missing previous month's report
    $show_warning = false;
    $warning_message = '';
    
    if (in_array('church_admin', (array) $user->roles) || in_array('church_reporter', (array) $user->roles) || in_array('district_church_admin', (array) $user->roles)) {
        $current_day = (int) current_time('j');
        $check_month = date('Y-m', strtotime('-1 month', current_time('timestamp')));
        $check_month_name = date('F Y', strtotime($check_month . '-01'));
        
        $check_query = new WP_Query([
            'post_type'   => 'attendance_report',
            'post_status' => 'publish',
            'meta_query'  => [
                [
                    'key'   => 'church',
                    'value' => $user_church_id,
                ],
                [
                    'key'   => 'report_month',
                    'value' => $check_month,
                ],
            ],
        ]);
        
        if (!$check_query->have_posts()) {
            $show_warning = true;
            if ($current_day <= 7) {
                $warning_message = sprintf(
                    __('Your %s attendance report is due by the 8th. Please submit it as soon as possible.', 'church-attendance-reports'),
                    $check_month_name
                );
            } else {
                $warning_message = sprintf(
                    __('Your %s attendance report is past due. Please submit it immediately.', 'church-attendance-reports'),
                    $check_month_name
                );
            }
        }
        wp_reset_postdata();
    }

    ob_start();
    ?>
    <div class="church-dashboard">
        <h2><?php esc_html_e('Church Dashboard', 'church-attendance-reports'); ?></h2>
        <p style="margin: 0 0 1.5em; font-size: 1.1em;"><strong><?php esc_html_e('Church:', 'church-attendance-reports'); ?></strong> <?php echo esc_html($church_name); ?></p>
        
        <?php if ($show_warning) : ?>
            <div class="car-warning-banner" style="background:#fffbe5;border-left:4px solid #ffeb3b;padding:12px;margin-bottom:16px;">
                <strong><?php esc_html_e('Reminder:', 'church-attendance-reports'); ?></strong> <?php echo esc_html($warning_message); ?>
            </div>
        <?php endif; ?>
        
        <div style="margin-bottom: 1em;">
            <button id="dashboard-export-csv"><?php esc_html_e('Export CSV', 'church-attendance-reports'); ?></button>
        </div>
        
        <div class="dashboard-table-wrapper">
            <table id="dashboard-reports-table" class="widefat">
                <colgroup>
                    <col style="width: 55px;">  <!-- ID -->
                    <col style="width: 110px;"> <!-- Month -->
                    <col style="width: 80px;">  <!-- In-Person -->
                    <col style="width: 70px;">  <!-- Online -->
                    <col style="width: 100px;"> <!-- Discipleship -->
                    <col style="width: 80px;">  <!-- Care List -->
                    <col style="width: 80px;">  <!-- Baptisms -->
                    <col style="width: 85px;">  <!-- Salvations -->
                    <col style="width: 100px;"> <!-- New Members -->
                    <col style="width: 90px;">  <!-- Submitted -->
                    <col style="width: 90px;">  <!-- Updated -->
                    <col style="width: 55px;">  <!-- Edited -->
                </colgroup>
                <thead>
                    <tr>
                        <th data-sort="id"><?php esc_html_e('ID', 'church-attendance-reports'); ?></th>
                        <th data-sort="report_month"><?php esc_html_e('Month', 'church-attendance-reports'); ?></th>
                        <th data-sort="in_person"><?php esc_html_e('In-Person', 'church-attendance-reports'); ?></th>
                        <th data-sort="online"><?php esc_html_e('Online', 'church-attendance-reports'); ?></th>
                        <th data-sort="discipleship"><?php esc_html_e('Discipleship', 'church-attendance-reports'); ?></th>
                        <th data-sort="acl"><?php esc_html_e('Care List', 'church-attendance-reports'); ?></th>
                        <th data-sort="baptisms"><?php esc_html_e('Baptisms', 'church-attendance-reports'); ?></th>
                        <th data-sort="salvations"><?php esc_html_e('Salvations', 'church-attendance-reports'); ?></th>
                        <th data-sort="new_members"><?php esc_html_e('New Members', 'church-attendance-reports'); ?></th>
                        <th data-sort="submitted_at"><?php esc_html_e('Submitted', 'church-attendance-reports'); ?></th>
                        <th data-sort="updated_at"><?php esc_html_e('Updated', 'church-attendance-reports'); ?></th>
                        <th style="width: 60px; text-align: center;"><?php esc_html_e('Edited', 'church-attendance-reports'); ?></th>
                    </tr>
                </thead>
                <tbody id="dashboard-reports-body"></tbody>
            </table>
        </div>
        
        <div class="pagination-controls" style="margin-top:1em; display: flex; justify-content: space-between; align-items: center;">
            <div>
                <?php esc_html_e('Rows per page:', 'church-attendance-reports'); ?>
                <select id="dashboard-rows-per-page">
                    <option value="10" selected>10</option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                </select>
            </div>
            <div>
                <button id="dashboard-prev-page"><?php esc_html_e('Prev', 'church-attendance-reports'); ?></button>
                <span id="dashboard-page-info"></span>
                <button id="dashboard-next-page"><?php esc_html_e('Next', 'church-attendance-reports'); ?></button>
            </div>
        </div>
    </div>
    
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const userCanEdit = <?php echo $can_edit ? 'true' : 'false'; ?>;
            const assignedChurchId = <?php echo intval($user_church_id); ?>;
            const currentUser = '<?php echo esc_js($user->user_login); ?>';

            let reportsData = [];
            let filteredReports = [];
            let currentPage = 1;
            let rowsPerPage = 10;
            let sortField = 'report_month';
            let sortDirection = 'desc';

            function formatMonth(monthStr) {
                if (!monthStr) return '';
                const [year, month] = monthStr.split('-');
                const date = new Date(parseInt(year), parseInt(month) - 1, 1);
                return date.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
            }

            function getUpdatedAt(report) {
                if (report.versions && report.versions.length > 1) {
                    const lastVersion = report.versions[report.versions.length - 1];
                    const ts = lastVersion.timestamp || lastVersion.date;
                    if (ts) {
                        const d = new Date(ts);
                        if (!isNaN(d.getTime())) {
                            return d.toLocaleString();
                        }
                    }
                }
                return '';
            }

            async function fetchReports() {
                try {
                    const response = await fetch('<?php echo admin_url('admin-ajax.php?action=car_fetch_reports_json'); ?>');
                    const data = await response.json();
                    
                    console.log('Fetched reports:', data); // Debug log
                    
                    if (!Array.isArray(data)) {
                        console.error('Reports data is not an array:', data);
                        reportsData = [];
                        filteredReports = [];
                        renderTable();
                        return;
                    }
                    
                    // Filter for this church and handle both old (attendance_date) and new (report_month) formats
                    reportsData = data.filter(r => {
                        if (r.church_id != assignedChurchId) return false;
                        
                        // Accept reports with report_month OR attendance_date (for backwards compatibility)
                        const hasValidMonth = r.report_month && r.report_month !== '';
                        const hasValidDate = r.attendance_date && r.attendance_date !== '1970-01-01';
                        
                        return hasValidMonth || hasValidDate;
                    }).map(r => {
                        // If no report_month but has attendance_date, derive report_month
                        if (!r.report_month && r.attendance_date) {
                            const parts = r.attendance_date.split('-');
                            r.report_month = parts[0] + '-' + parts[1]; // YYYY-MM, no Date() parse needed
                        }
                        
                        // Add updated_at for sorting
                        if (r.versions && r.versions.length > 1) {
                            const lastVersion = r.versions[r.versions.length - 1];
                            const ts = lastVersion.timestamp || lastVersion.date;
                            r.updated_at = ts || '';
                        } else {
                            r.updated_at = '';
                        }
                        
                        return r;
                    });
                    
                    console.log('Filtered reports:', reportsData); // Debug log
                    
                    filteredReports = reportsData;
                    sortReports();
                } catch (e) {
                    console.error("Failed to fetch or parse reports:", e);
                    alert('Error loading reports. Please refresh the page.');
                }
            }

            function sortReports() {
                filteredReports.sort((a, b) => {
                    let valA = a[sortField];
                    let valB = b[sortField];
                    if (sortField === 'report_month') {
                        // YYYY-MM strings sort correctly lexicographically — no Date() needed
                        valA = valA || '';
                        valB = valB || '';
                    } else if (sortField === 'updated_at' || sortField === 'submitted_at') {
                        valA = valA ? new Date(valA) : new Date(0);
                        valB = valB ? new Date(valB) : new Date(0);
                    }
                    if (valA < valB) return sortDirection === 'asc' ? -1 : 1;
                    if (valA > valB) return sortDirection === 'asc' ? 1 : -1;
                    return 0;
                });
                renderTable();
            }

            function renderTable() {
                const tbody = document.getElementById('dashboard-reports-body');
                tbody.innerHTML = '';
                const startIdx = (currentPage - 1) * rowsPerPage;
                const endIdx = startIdx + rowsPerPage;
                const pageReports = filteredReports.slice(startIdx, endIdx);
                
                pageReports.forEach(report => {
                    const row = document.createElement('tr');
                    const isEdited = report.versions && report.versions.length > 1;
                    
                    // Debug: Log first report to see available fields
                    if (pageReports.indexOf(report) === 0) {
                        console.log('Sample report object:', report);
                    }
                    
                    // Try both field names for submitted date
                    const submittedDate = report.submitted_at || report.date_reported || report.attendance_date;
                    const submittedAtStr = submittedDate ? new Date(submittedDate).toLocaleDateString() : '';
                    
                    const monthStr = formatMonth(report.report_month);
                    const updatedAtStr = getUpdatedAt(report);

                    let versionHistoryHtml = '';
                    if (isEdited && report.versions && report.versions.length > 0) {
                        versionHistoryHtml = report.versions.map((v, idx) => {
                            const timestamp = v.timestamp || v.date;
                            let dateStr = 'Unknown date';
                            if (timestamp) {
                                try {
                                    const date = new Date(timestamp);
                                    if (!isNaN(date.getTime())) {
                                        dateStr = date.toLocaleString();
                                    }
                                } catch (e) {
                                    dateStr = 'Invalid date';
                                }
                            }
                            const label = idx === 0 ? 'Submitted' : 'Edited';
                            return `<strong>${label}:</strong> ${v.user || 'Unknown'} on ${dateStr}`;
                        }).join('<br>');
                    }

                    row.innerHTML = `
                        <td><strong>${report.id}</strong></td>
                        <td>${monthStr}</td>
                        <td class="editable-cell" data-id="${report.id}" data-field="in_person" data-value="${report.in_person}">${report.in_person}</td>
                        <td class="editable-cell" data-id="${report.id}" data-field="online" data-value="${report.online}">${report.online}</td>
                        <td class="editable-cell" data-id="${report.id}" data-field="discipleship" data-value="${report.discipleship}">${report.discipleship}</td>
                        <td class="editable-cell" data-id="${report.id}" data-field="acl" data-value="${report.acl}">${report.acl}</td>
                        <td class="editable-cell" data-id="${report.id}" data-field="baptisms" data-value="${report.baptisms}">${report.baptisms}</td>
                        <td class="editable-cell" data-id="${report.id}" data-field="salvations" data-value="${report.salvations}">${report.salvations}</td>
                        <td class="editable-cell" data-id="${report.id}" data-field="new_members" data-value="${report.new_members}">${report.new_members}</td>
                        <td style="font-size: 15px; text-align: center;">${submittedAtStr}</td>
                        <td style="font-size: 15px; text-align: center;">${updatedAtStr}</td>
                        <td style="width: 60px; text-align: center;">${isEdited ? `<span class="tooltip-icon">✏️<span class="tooltip-content">${versionHistoryHtml}</span></span>` : ''}</td>
                    `;
                    row.dataset.reportId = report.id;
                    
                    if (userCanEdit) {
                        row.style.cursor = 'pointer';
                        row.addEventListener('click', (e) => {
                            if (e.target.tagName === 'INPUT') return;
                            makeRowEditable(row);
                        });
                    }
                    tbody.appendChild(row);
                });
                
                const totalPages = Math.ceil(filteredReports.length / rowsPerPage) || 1;
                document.getElementById('dashboard-page-info').textContent =
                    `<?php esc_html_e('Page', 'church-attendance-reports'); ?> ${currentPage} <?php esc_html_e('of', 'church-attendance-reports'); ?> ${totalPages}`;
            }

            function makeRowEditable(row) {
                if (row.classList.contains('editing')) return;
                
                document.querySelectorAll('tr.editing').forEach(r => {
                    if (r !== row) makeRowReadOnly(r);
                });
                
                row.classList.add('editing');
                const editableCells = row.querySelectorAll('.editable-cell');
                
                editableCells.forEach(cell => {
                    const value = cell.dataset.value;
                    const field = cell.dataset.field;
                    const id = cell.dataset.id;
                    cell.innerHTML = `<input type="number" data-id="${id}" data-field="${field}" value="${value}" class="inline-edit" style="width: 60px; padding: 4px;">`;
                    const input = cell.querySelector('input');
                    
                    // Update total on input
                    if (editableCells[0] === cell) {
                        input.focus();
                        input.select();
                    }
                });
                
                const lastCell = row.querySelector('td:last-child');
                const originalContent = lastCell.innerHTML;
                lastCell.innerHTML = `
                    <div style="display: flex; flex-direction: column; align-items: center; gap: 4px;">
                        ${originalContent}
                        <div class="edit-actions" style="display: flex; flex-direction: column; gap: 2px;">
                            <button class="save-btn button button-small button-primary" style="padding: 2px 6px; font-size: 11px;"><?php esc_html_e('Save', 'church-attendance-reports'); ?></button>
                            <button class="cancel-btn button button-small" style="padding: 2px 6px; font-size: 11px;"><?php esc_html_e('Cancel', 'church-attendance-reports'); ?></button>
                        </div>
                    </div>
                `;
                
                lastCell.querySelector('.save-btn').addEventListener('click', (e) => {
                    e.stopPropagation();
                    saveRowEdits(row);
                });
                
                lastCell.querySelector('.cancel-btn').addEventListener('click', (e) => {
                    e.stopPropagation();
                    makeRowReadOnly(row);
                });
            }

            function makeRowReadOnly(row) {
                row.classList.remove('editing');
                const editableCells = row.querySelectorAll('.editable-cell');
                editableCells.forEach(cell => {
                    const input = cell.querySelector('input');
                    if (input) {
                        cell.innerHTML = cell.dataset.value;
                    }
                });
                
                // Restore version history if it exists
                const lastCell = row.querySelector('td:last-child');
                const actions = lastCell.querySelector('.edit-actions');
                if (actions) {
                    const parent = actions.parentElement;
                    actions.remove();
                    // Keep the version history icon if it exists
                    const tooltipIcon = parent.querySelector('.tooltip-icon');
                    if (tooltipIcon) {
                        lastCell.innerHTML = tooltipIcon.outerHTML;
                    } else {
                        lastCell.innerHTML = '';
                    }
                }
            }

            async function saveRowEdits(row) {
                const inputs = row.querySelectorAll('input.inline-edit');
                const updates = {};
                let reportId = null;
                
                inputs.forEach(input => {
                    reportId = input.dataset.id;
                    const field = input.dataset.field;
                    updates[field] = parseInt(input.value) || 0;
                });
                
                if (!reportId) return;
                
                // Show saving state
                const saveBtn = row.querySelector('.save-btn');
                const originalText = saveBtn.textContent;
                saveBtn.textContent = '<?php esc_html_e('Saving...', 'church-attendance-reports'); ?>';
                saveBtn.disabled = true;
                
                try {
                    const response = await fetch('<?php echo admin_url('admin-ajax.php'); ?>', {
                        method: 'POST',
                        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                        body: new URLSearchParams({
                            action: 'car_update_attendance',
                            post_id: reportId,
                            ...updates,
                            username: currentUser
                        })
                    });
                    
                    const result = await response.json();
                    
                    if (result.success) {
                        // Update the data attributes
                        inputs.forEach(input => {
                            const cell = input.closest('.editable-cell');
                            cell.dataset.value = input.value;
                        });
                        
                        // Refresh from server
                        await fetchReports();
                        
                        // Show success feedback
                        row.style.backgroundColor = '#d4edda';
                        setTimeout(() => {
                            row.style.backgroundColor = '';
                        }, 1000);
                    } else {
                        alert('<?php esc_html_e('Failed to save changes:', 'church-attendance-reports'); ?> ' + (result.data || '<?php esc_html_e('Unknown error', 'church-attendance-reports'); ?>'));
                        saveBtn.textContent = originalText;
                        saveBtn.disabled = false;
                    }
                } catch (error) {
                    console.error('Save error:', error);
                    alert('<?php esc_html_e('Failed to save changes. Please try again.', 'church-attendance-reports'); ?>');
                    saveBtn.textContent = originalText;
                    saveBtn.disabled = false;
                }
            }

            // Pagination controls
            document.getElementById('dashboard-prev-page').addEventListener('click', () => {
                if (currentPage > 1) {
                    currentPage--;
                    renderTable();
                }
            });
            
            document.getElementById('dashboard-next-page').addEventListener('click', () => {
                const totalPages = Math.ceil(filteredReports.length / rowsPerPage);
                if (currentPage < totalPages) {
                    currentPage++;
                    renderTable();
                }
            });
            
            document.getElementById('dashboard-rows-per-page').addEventListener('change', e => {
                rowsPerPage = parseInt(e.target.value);
                currentPage = 1;
                renderTable();
            });

            // Sortable column headers
            document.querySelectorAll('#dashboard-reports-table th[data-sort]').forEach(th => {
                th.style.cursor = 'pointer';
                th.addEventListener('click', () => {
                    const field = th.getAttribute('data-sort');
                    if (sortField === field) {
                        sortDirection = sortDirection === 'asc' ? 'desc' : 'asc';
                    } else {
                        sortField = field;
                        sortDirection = 'asc';
                    }
                    sortReports();
                });
            });

            // CSV Export
            document.getElementById('dashboard-export-csv').addEventListener('click', () => {
                const headers = ['ID','Month','In-Person','Online','Discipleship','Care List','Baptisms','Salvations','New Members','Submitted','Updated'];
                const csvRows = [];
                csvRows.push(headers.join(','));
                
                filteredReports.forEach(r => {
                    const month = formatMonth(r.report_month);
                    const submittedDate = r.submitted_at || r.date_reported;
                    const submitted = submittedDate ? new Date(submittedDate).toLocaleDateString() : '';
                    const updated = getUpdatedAt(r);
                    
                    const row = [
                        r.id,
                        month,
                        r.in_person,
                        r.online,
                        r.discipleship,
                        r.acl,
                        r.baptisms,
                        r.salvations,
                        r.new_members,
                        submitted,
                        updated
                    ].map(val => `"${String(val).replace(/"/g,'""')}"`).join(',');
                    csvRows.push(row);
                });
                
                const csvContent = csvRows.join('\n');
                const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
                const link = document.createElement('a');
                link.href = URL.createObjectURL(blob);
                link.download = 'attendance_reports.csv';
                document.body.appendChild(link);
                link.click();
                document.body.removeChild(link);
            });

            // Tooltip handling - append to body to escape overflow containers
            let activeTooltip = null;
            document.addEventListener('mouseover', function(e) {
                const icon = e.target.closest('.tooltip-icon');
                if (!icon) return;
                const content = icon.querySelector('.tooltip-content');
                if (!content) return;
                
                if (activeTooltip) activeTooltip.remove();
                
                const tip = document.createElement('div');
                tip.className = 'car-tooltip';
                tip.innerHTML = content.innerHTML;
                document.body.appendChild(tip);
                
                const rect = icon.getBoundingClientRect();
                tip.style.top = (rect.bottom + 8) + 'px';
                tip.style.right = (window.innerWidth - rect.right) + 'px';
                activeTooltip = tip;
            });
            document.addEventListener('mouseout', function(e) {
                const icon = e.target.closest('.tooltip-icon');
                if (icon && activeTooltip) {
                    activeTooltip.remove();
                    activeTooltip = null;
                }
            });

            // Initial load
            fetchReports();

            // Handle success messages from URL
            const urlParams = new URLSearchParams(window.location.search);
            if (urlParams.get('report_status') === 'success') {
                const successMsg = document.createElement('div');
                successMsg.className = 'notice notice-success';
                successMsg.style.cssText = 'padding: 12px; margin: 20px 0; background: #d4edda; border-left: 4px solid #28a745; color: #155724;';
                successMsg.textContent = '<?php esc_html_e('Attendance report submitted successfully.', 'church-attendance-reports'); ?>';
                document.querySelector('.church-dashboard').insertBefore(successMsg, document.querySelector('.church-dashboard').firstChild);
                window.history.replaceState({}, document.title, window.location.pathname);
                setTimeout(() => { fetchReports(); }, 500);
            } else if (urlParams.get('report_status') === 'updated') {
                const updateMsg = document.createElement('div');
                updateMsg.className = 'notice notice-success';
                updateMsg.style.cssText = 'padding: 12px; margin: 20px 0; background: #d4edda; border-left: 4px solid #28a745; color: #155724;';
                updateMsg.textContent = '<?php esc_html_e('Attendance report updated successfully.', 'church-attendance-reports'); ?>';
                document.querySelector('.church-dashboard').insertBefore(updateMsg, document.querySelector('.church-dashboard').firstChild);
                window.history.replaceState({}, document.title, window.location.pathname);
                setTimeout(() => { fetchReports(); }, 500);
            }
        });
    </script>
    
    <style>
        .church-dashboard button,
        .church-dashboard .button.button-primary {
            background-color: #3aa6b9 !important;
            color: #fff !important;
            border: none !important;
            padding: 8px 16px;
            border-radius: 4px;
            cursor: pointer;
        }
        .church-dashboard button:hover,
        .church-dashboard .button.button-primary:hover {
            background-color: #2e8a9a !important;
        }
        .editable-cell {
            transition: background-color 0.2s;
            text-align: center;
        }
        .editable-cell:hover {
            background-color: #f0f8ff;
        }
        /* Center numeric/date columns; leave ID and Month left-aligned */
        #dashboard-reports-table th:nth-child(n+3),
        #dashboard-reports-table td:nth-child(n+3) {
            text-align: center;
        }
        #dashboard-reports-table th {
            white-space: nowrap;
            padding: 8px 6px;
            font-size: 15px;
        }
        #dashboard-reports-table td {
            padding: 8px 6px;
            font-size: 15px;
        }
        tr.editing {
            background-color: #fffacd;
        }
        .tooltip-icon {
            position: relative;
            cursor: help;
        }
        .tooltip-content {
            display: none;
        }
        .car-tooltip {
            position: fixed;
            background-color: #333;
            color: #fff;
            text-align: left;
            border-radius: 6px;
            padding: 10px 12px;
            z-index: 999999;
            font-size: 12px;
            line-height: 1.6;
            white-space: nowrap;
            box-shadow: 0 2px 8px rgba(0,0,0,0.3);
            pointer-events: none;
        }
        .edit-actions {
            display: flex;
            flex-direction: column;
            gap: 2px;
            width: 100%;
        }
        .edit-actions button {
            width: 100%;
            padding: 2px 4px;
            font-size: 11px;
        }
        .inline-edit {
            width: 60px;
            padding: 4px;
            border: 1px solid #ddd;
            border-radius: 3px;
        }
        #dashboard-reports-table th:last-child,
        #dashboard-reports-table td:last-child {
            width: 60px;
            max-width: 60px;
            text-align: center;
        }
    </style>
    <?php
    return ob_get_clean();
}