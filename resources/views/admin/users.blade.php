@extends('layouts.admin')

@section('content')
    <style>
        /* Chips shown in the table cells */
        .list-tags {
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
        }

        .list-tag {
            display: inline-block;
            padding: 2px 8px;
            font-size: 0.75rem;
            line-height: 1.4;
            border-radius: 12px;
            background: #eef2f7;
            color: #334155;
            white-space: normal;
        }

        /* Chips shown inside the Areas of Research Expertise field */
        .tag-chips {
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
            margin-bottom: 4px;
        }

        .tag-chips:empty {
            display: none;
        }

        .area-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 2px 8px;
            font-size: 0.8rem;
            border-radius: 12px;
            background: #e0ecff;
            color: #1e3a8a;
        }

        .area-chip-remove {
            border: 0;
            background: none;
            padding: 0;
            line-height: 1;
            font-size: 1rem;
            color: inherit;
            cursor: pointer;
        }
    </style>

    <!-- List -->
    <section class="inner_p">
        <div class="content_top_wrapper">
            <div class="p_cards">

                <div class="heading">
                    User Management
                </div>

                <div class="table-controls">
                    <button type="button" class="add-btn" id="openCreateModalBtn">Create User</button> &nbsp; &nbsp;
                    <input type="text" id="searchInput" class="form-control form-control-sm" style="width: 220px;"
                        placeholder="Search users..."> &nbsp; &nbsp;
                    <button class="btn btn-outline-secondary btn-sm" id="clearSearch">Clear</button>
                </div>

                <div class="table-container" style="margin: 0;">
                    <table class="status-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Departments</th>
                                <th>Areas of Research Expertise</th>
                                <th>Roles</th>
                                <th>Permissions (via roles)</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody id="usersTableBody">
                            <tr>
                                <td colspan="8" class="text-center text-muted py-4">Loading…</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="pagination-style-group">
                    <span>Show</span>
                    <select id="perPageSelect" class="form-select form-select-sm" style="width: 100px;">
                        <option value="5">5</option>
                        <option value="10" selected>10</option>
                        <option value="25">25</option>
                        <option value="50">50</option>
                    </select>
                    <span>Entries</span>
                </div>

                <div class="pagination-footet-two ">
                    <div id="paginationInfo"></div>
                    <nav>
                        <ul class="pagination pagination-sm mb-0" id="paginationLinks"></ul>
                    </nav>
                </div>

            </div>
        </div>
    </section>

    <!-- CREATE MODAL -->
    <div class="modal fade" id="createUserModal" tabindex="-1" aria-labelledby="createUserModallabel"
        style="display: none;" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-xl">
            <div class="modal-content">

                <div class="modal-header">
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body">

                    <div class="top">
                        <div class="pop-title" id="createUserModallabel">Create New User</div>
                    </div>


                    <div class="middle-3 middle">

                        <!-- Name -->
                        <span class="input-set">
                            <label>Name <span class="text-danger">*</span></label>
                            <input type="text" id="createName" class="content_show" placeholder="Full name">
                            <div class="invalid-feedback" id="createNameError"></div>
                        </span>

                        <!-- Email -->
                        <span class="input-set">
                            <label>Email <span class="text-danger">*</span></label>
                            <input type="email" id="createEmail" class="content_show" placeholder="email@example.com">
                            <div class="invalid-feedback" id="createEmailError"></div>
                        </span>

                        <!-- Password -->
                        <span class="input-set">
                            <label>Password <span class="text-danger">*</span></label>
                            <input type="password" id="createPassword" class="content_show">
                            <div class="invalid-feedback" id="createPasswordError"></div>
                        </span>

                        <!-- Confirm Password -->
                        <span class="input-set">
                            <label>Confirm Password <span class="text-danger">*</span></label>
                            <input type="password" id="createPasswordConfirm" class="content_show">
                        </span>

                        <!-- Departments (multi-select, required only for Reviewer) -->
                        <span class="input-set">
                            <label>Departments
                                <span class="text-danger reviewer-required d-none">*</span>
                            </label>
                            <div class="dropdown">
                                <button type="button" class="content_show text-start w-100 dropdown-toggle"
                                    id="createDepartmentBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside"
                                    aria-expanded="false">
                                    <span id="createDepartmentLabel"
                                        style="display:inline-block;max-width:90%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;vertical-align:bottom;">Select
                                        departments</span>
                                </button>
                                <div class="dropdown-menu w-100 p-2" id="createDepartmentList"
                                    style="max-height:220px;overflow-y:auto;"></div>
                            </div>
                            <!-- display / error anchor only; the array is kept in JS -->
                            <input type="hidden" id="createDepartment">
                            <div class="invalid-feedback" id="createDepartmentError"></div>
                        </span>

                        <!-- Areas of Research Expertise (multi-value, required only for Reviewer) -->
                        <span class="input-set">
                            <label>Areas of Research Expertise
                                <span class="text-danger reviewer-required d-none">*</span>
                            </label>
                            <div id="createAreasChips" class="tag-chips"></div>
                            <input type="text" id="createAreasOfExpertise" class="content_show"
                                placeholder="Type an area and press Enter or comma" autocomplete="off">
                            <div class="invalid-feedback" id="createAreasOfExpertiseError"></div>
                            <small class="text-muted">Add as many as needed, e.g. Machine Learning, Bioinformatics</small>
                        </span>

                    </div>

                    <!-- Role -->
                    <div class=" mt-5">
                        <label>Assign Roles <span>Permissions are automatically inherited
                                from the assigned roles</span></label> <br>
                        <div id="createRolesBox" class="row border rounded p-2 g-2 bg-white">
                            <div class="col-12 text-center text-muted py-2">Loading...</div>
                        </div>
                        <small class="text-muted">Departments and Areas of Research Expertise are mandatory when the
                            Reviewer role is selected.</small>
                    </div>

                    <!-- Btn -->
                    <div class="bottom-btn">
                        <button type="button" class="red" data-bs-dismiss="modal" aria-label="Close"> Cancel </button>
                        <button type="button" class="blue" id="createUserBtn">
                            <span id="createBtnSpinner" class="spinner-border spinner-border-sm d-none me-1"></span>
                            <span id="createBtnText">Create User</span>
                        </button>
                    </div>

                </div>

            </div>
        </div>
    </div>

    <!-- EDIT MODAL -->
    <div class="modal fade" id="editUserModal" tabindex="-1" aria-hidden="true" aria-labelledby="editUserModallabel"
        style="display: none;">
        <div class="modal-dialog modal-dialog-centered modal-xl">
            <div class="modal-content">

                <div class="modal-header">
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body">

                    <div class="top">
                        <div class="pop-title" id="editUserModallabel">Edit User — <span id="editUserName"></span></div>
                    </div>

                    <input type="hidden" id="editUserId" value="">

                    <div class="middle-3 middle">

                        <!-- Departments (multi-select, required only for Reviewer) -->
                        <span class="input-set">
                            <label>Departments
                                <span class="text-danger reviewer-required d-none">*</span>
                            </label>
                            <div class="dropdown">
                                <button type="button" class="content_show text-start w-100 dropdown-toggle"
                                    id="editDepartmentBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside"
                                    aria-expanded="false">
                                    <span id="editDepartmentLabel"
                                        style="display:inline-block;max-width:90%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;vertical-align:bottom;">Select
                                        departments</span>
                                </button>
                                <div class="dropdown-menu w-100 p-2" id="editDepartmentList"
                                    style="max-height:220px;overflow-y:auto;"></div>
                            </div>
                            <!-- display / error anchor only; the array is kept in JS -->
                            <input type="hidden" id="editDepartment">
                            <div class="invalid-feedback" id="editDepartmentError"></div>
                        </span>

                        <!-- Areas of Research Expertise (multi-value, required only for Reviewer) -->
                        <span class="input-set">
                            <label>Areas of Research Expertise
                                <span class="text-danger reviewer-required d-none">*</span>
                            </label>
                            <div id="editAreasChips" class="tag-chips"></div>
                            <input type="text" id="editAreasOfExpertise" class="content_show"
                                placeholder="Type an area and press Enter or comma" autocomplete="off">
                            <div class="invalid-feedback" id="editAreasOfExpertiseError"></div>
                            <small class="text-muted">Add as many as needed, e.g. Machine Learning, Bioinformatics</small>
                        </span>

                    </div>

                    <div class="">
                        <label>Assign Roles</label>

                        <div id="editRolesBox" class="content_show">
                            <div class="col-12 text-center text-muted py-2">Loading...</div>
                        </div>
                    </div>

                    <div class="reason" id="rolePermsPreviewWrap" style="display:none">
                        <label>Permissions granted by selected roles</label>
                        <div id="rolePermsPreview"></div>
                    </div>

                    <!-- Btn -->
                    <div class="bottom-btn">
                        <button type="button" class="red" data-bs-dismiss="modal" aria-label="Close"> Cancel
                        </button>
                        <button type="button" class="blue" id="editUserBtn">
                            <span id="editBtnSpinner" class="spinner-border spinner-border-sm d-none me-1"></span>
                            <span id="editBtnText">Save Changes</span>
                        </button>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <!-- PERMISSIONS MODAL (shows all permissions of one user) -->
    <div class="modal fade" id="permissionsModal" tabindex="-1" aria-hidden="true"
        aria-labelledby="permissionsModalLabel">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">

                <div class="modal-header">
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body">
                    <div class="perm-modal-head">
                        <div class="perm-modal-title" id="permissionsModalLabel">
                            Permissions — <span id="permModalUserName"></span>
                        </div>
                        <span class="perm-modal-count"><span id="permModalCount">0</span> total</span>
                    </div>

                    <div id="permModalList" class="perm-modal-list"></div>

                    <div class="bottom-btn">
                        <button type="button" class="red" data-bs-dismiss="modal" aria-label="Close">Close</button>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <!-- DELETE MODAL -->
    <div class="modal fade" id="deleteUserModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 rounded-4">
                <div class="modal-body text-center py-4 px-4">
                    <div class="delete-icon-wrap mx-auto mb-3">
                        <i class="bi bi-exclamation-triangle-fill text-danger" style="font-size:2.8rem;"></i>
                    </div>
                    <h6 class="fw-semibold mb-1">Are you sure?</h6>
                    <p class="text-muted mb-3" style="font-size:0.9rem;">
                        You are about to delete user <strong class="text-dark" id="deleteUserName"></strong>.
                        <br>This action <strong>cannot</strong> be undone.
                    </p>
                    <input type="hidden" id="deleteUserId">
                    <div id="deleteModalError" class="alert alert-danger d-none py-2 text-start"
                        style="font-size:0.85rem;">
                        <i class="bi bi-x-circle me-1"></i><span id="deleteModalErrorText"></span>
                    </div>
                </div>
                <div class="modal-footer border-0 justify-content-center gap-2 pb-4">
                    <button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">No, Cancel</button>
                    <button type="button" class="btn btn-danger px-4" id="deleteUserBtn">
                        <span id="deleteBtnText"><i class="bi bi-trash3 me-1"></i>Yes, Delete</span>
                        <span id="deleteBtnSpinner" class="spinner-border spinner-border-sm d-none ms-1"></span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- TOAST NOTIFICATION -->
    <div class="toast-container position-fixed top-0 end-0 p-3" style="z-index: 9999">
        <div id="appToast" class="toast align-items-center border-0 shadow-lg" role="alert" aria-live="assertive"
            aria-atomic="true">
            <div class="d-flex align-items-center gap-3 px-3 py-3">
                <div id="toastIconWrap" class="toast-icon-wrap flex-shrink-0">
                    <i id="toastIcon" class="bi fs-5"></i>
                </div>
                <div class="flex-grow-1">
                    <div id="toastTitle" class="fw-semibold" style="font-size:0.9rem;"></div>
                    <div id="toastMessage" class="opacity-75" style="font-size:0.8rem;"></div>
                </div>
                <button type="button" class="btn-close btn-close-white flex-shrink-0 ms-2"
                    data-bs-dismiss="toast"></button>
            </div>
            <div id="toastProgressBar" class="toast-progress-bar"></div>
        </div>
    </div>
@endsection

@section('scripts')
    <script src="{{ asset('assets/js/admin/users.js') }}"></script> 
@endsection