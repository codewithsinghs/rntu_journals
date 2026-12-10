const API_BASE = "/api/admin/roles";
const PERM_API = "/api/admin/roles/permissions";

let currentPage = 1;
let currentSearch = "";
let currentPerPage = 10;
let searchTimer = null;
let allPermissions = [];
let rolesById = {}; // cache of the roles on the current page (used by edit + permissions modals)

// ── Authenticated fetch ───────────────────────────────────────────
async function authFetch(url, options = {}) {
    options.credentials = "same-origin";
    options.headers = {
        "X-Requested-With": "XMLHttpRequest",
        Accept: "application/json",
        ...options.headers,
    };
    return fetch(url, options);
}

// ── Escape HTML ───────────────────────────────────────────────────
function escapeHtml(value) {
    return String(value ?? "")
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#39;");
}

// ── Toast Notification ────────────────────────────────────────────
function showToast(message, type = "success") {
    const toast = document.getElementById("appToast");
    const icon = document.getElementById("toastIcon");
    const titleEl = document.getElementById("toastTitle");
    const messageEl = document.getElementById("toastMessage");

    toast.classList.remove("toast-success", "toast-danger", "toast-warning");
    toast.classList.add(`toast-${type}`);

    const config = {
        success: {
            icon: "bi-check-circle-fill",
            title: "Success",
        },
        danger: {
            icon: "bi-x-circle-fill",
            title: "Error",
        },
        warning: {
            icon: "bi-exclamation-circle-fill",
            title: "Warning",
        },
    };
    const cfg = config[type] || config.success;

    icon.className = `bi ${cfg.icon} fs-5`;
    titleEl.textContent = cfg.title;
    messageEl.textContent = message;

    const bar = document.getElementById("toastProgressBar");
    bar.style.display = "none";
    void bar.offsetWidth;
    bar.style.display = "";

    new bootstrap.Toast(toast, {
        delay: 4000,
    }).show();
}

// ── Field error helpers ───────────────────────────────────────────
function setFieldError(id, message) {
    const input = document.getElementById(id);
    const error = document.getElementById(id + "Error");
    if (input) input.classList.add("is-invalid");
    if (error) error.textContent = message;
}

function clearAllErrors(...ids) {
    ids.forEach((id) => {
        const input = document.getElementById(id);
        const error = document.getElementById(id + "Error");
        if (input) input.classList.remove("is-invalid");
        if (error) error.textContent = "";
    });
}

function getCheckedPermissions(containerId) {
    return [
        ...document.querySelectorAll(
            `#${containerId} input[type=checkbox]:checked`,
        ),
    ].map((cb) => parseInt(cb.value));
}

// ── Load Permissions (cached) ─────────────────────────────────────
async function fetchPermissions() {
    if (allPermissions.length) return allPermissions;
    try {
        const res = await authFetch(PERM_API);
        const json = await res.json();
        if (json.status) allPermissions = json.data;
    } catch (err) {
        console.error("Failed to fetch permissions", err);
    }
    return allPermissions;
}

// ── Render Permission Checkboxes ──────────────────────────────────
function renderPermissionBoxes(containerId, checkedIds = []) {
    const box = document.getElementById(containerId);
    if (!allPermissions.length) {
        box.innerHTML = `<div class="col-12 text-muted text-center py-2">No permissions available.</div>`;
        return;
    }
    box.innerHTML = allPermissions
        .map(
            (p) => `
                <div class="col-md-3 mb-1">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox"
                            name="permissions[]"
                            value="${p.id}"
                            id="${containerId}_perm_${p.id}"
                            ${checkedIds.includes(p.id) ? "checked" : ""}>
                        <label class="form-check-label" for="${containerId}_perm_${p.id}">
                            ${escapeHtml(p.name)}
                        </label>
                    </div>
                </div>
            `,
        )
        .join("");
}

// ── Permissions cell: first permission + "+N" button ──────────────
function renderPermissionsCell(role) {
    const perms = role.permissions || [];

    if (!perms.length) {
        return `<span class="adm-pill-muted">No permissions</span>`;
    }

    const first = `<span class="green-btn">${escapeHtml(perms[0].name)}</span>`;
    const more =
        perms.length > 1
            ? `<button type="button" class="perm-more-btn"
                    onclick="openPermissionsModal(${role.id})"
                    title="Show all ${perms.length} permissions">+${perms.length - 1}</button>`
            : "";

    return `<div class="perm-list">${first}${more}</div>`;
}

// ── Permissions modal (all permissions of one role) ───────────────
function openPermissionsModal(id) {
    const role = rolesById[id];
    if (!role) {
        showToast("Role not found. Please refresh the page.", "danger");
        return;
    }

    const perms = role.permissions || [];

    document.getElementById("permModalRoleName").textContent = role.name;
    document.getElementById("permModalCount").textContent = perms.length;
    document.getElementById("permModalList").innerHTML = perms.length
        ? perms
              .map(
                  (p) =>
                      `<span class="green-btn">${escapeHtml(p.name)}</span>`,
              )
              .join("")
        : `<span class="adm-pill-muted">None</span>`;

    bootstrap.Modal.getOrCreateInstance(
        document.getElementById("permissionsModal"),
    ).show();
}

// ── Load Roles ────────────────────────────────────────────────────
async function loadRoles(page = 1) {
    currentPage = page;

    const params = new URLSearchParams({
        page: currentPage,
        per_page: currentPerPage,
    });
    if (currentSearch.trim()) params.append("search", currentSearch.trim());

    const tbody = document.getElementById("rolesTableBody");
    tbody.innerHTML = `<tr><td colspan="5" class="text-center text-muted py-4">Loading…</td></tr>`;

    try {
        const res = await authFetch(`${API_BASE}?${params}`);
        const json = await res.json();

        if (!json.status || !json.data.length) {
            rolesById = {};
            tbody.innerHTML = `<tr><td colspan="5" class="text-center text-muted py-4">No roles found.</td></tr>`;
            document.getElementById("paginationInfo").textContent =
                "Showing 0 to 0 of 0 entries";
            document.getElementById("paginationLinks").innerHTML = "";
            return;
        }

        const { current_page, last_page, per_page, total } = json.meta;
        const from = (current_page - 1) * per_page + 1;
        const to = Math.min(current_page * per_page, total);

        rolesById = {};
        json.data.forEach((r) => (rolesById[r.id] = r));

        tbody.innerHTML = json.data
            .map((role, index) => {
                const permBadges = renderPermissionsCell(role);

                const isAdmin = role.name === "admin";
                const deleteBtn = isAdmin
                    ? `<span class="yellow-btn">Protected</span>`
                    : `<button class="delete-btn" data-name="${escapeHtml(role.name)}"
                            onclick="openDeleteModal(${role.id}, this.dataset.name)">Delete</button>`;

                return `
                    <tr>
                        <td>${(currentPage - 1) * currentPerPage + index + 1}</td>
                        <td><span class="edit-btn">${escapeHtml(role.name)}</span></td>
                        <td><span class="adm-pill-muted" style="text-wrap-mode: wrap;">${escapeHtml(role.guard_name)}</span></td>
                        <td class="perm-cell">${permBadges}</td>
                        <td>
                            <div class="d-flex mt-4">
                                <button class="edit-btn" onclick="openEditModal(${role.id})">
                                    Edit
                                </button>
                                ${deleteBtn}
                            </div>
                        </td>
                    </tr>
                `;
            })
            .join("");

        document.getElementById("paginationInfo").textContent =
            `Showing ${from}–${to} of ${total} roles`;

        renderPagination(current_page, last_page);
    } catch (err) {
        console.error(err);
        tbody.innerHTML = `<tr><td colspan="5" class="text-center text-danger py-4">Failed to load roles.</td></tr>`;
        showToast("Failed to load roles.", "danger");
    }
}

// ── Pagination ────────────────────────────────────────────────────
function renderPagination(current, last) {
    const ul = document.getElementById("paginationLinks");
    ul.innerHTML = "";
    if (last <= 1) return;

    const makeItem = (label, page, disabled = false, active = false) => {
        const li = document.createElement("li");
        li.className = `page-item${disabled ? " disabled" : ""}${active ? " active" : ""}`;
        const a = document.createElement("a");
        a.className = "page-link";
        a.href = "#";
        a.innerHTML = label;
        if (!disabled && !active) {
            a.addEventListener("click", (e) => {
                e.preventDefault();
                loadRoles(page);
            });
        }
        li.appendChild(a);
        ul.appendChild(li);
    };

    makeItem("&laquo;", current - 1, current === 1);
    const pages = new Set();
    [1, last, current - 1, current, current + 1].forEach((p) => {
        if (p >= 1 && p <= last) pages.add(p);
    });
    let prev = null;
    [...pages]
        .sort((a, b) => a - b)
        .forEach((p) => {
            if (prev && p - prev > 1) makeItem("…", null, true);
            makeItem(p, p, false, p === current);
            prev = p;
        });
    makeItem("&raquo;", current + 1, current === last);
}

// ── Search ────────────────────────────────────────────────────────
document.getElementById("searchInput").addEventListener("input", (e) => {
    clearTimeout(searchTimer);
    currentSearch = e.target.value;
    searchTimer = setTimeout(() => loadRoles(1), 400);
});
document.getElementById("clearSearch").addEventListener("click", () => {
    document.getElementById("searchInput").value = "";
    currentSearch = "";
    loadRoles(1);
});

// ── Per Page ──────────────────────────────────────────────────────
document.getElementById("perPageSelect").addEventListener("change", (e) => {
    currentPerPage = parseInt(e.target.value);
    loadRoles(1);
});

// ── Create Modal ──────────────────────────────────────────────────
document
    .getElementById("openCreateModalBtn")
    .addEventListener("click", async () => {
        await fetchPermissions();
        renderPermissionBoxes("createPermissionsBox", []);
        document.getElementById("createRoleName").value = "";
        clearAllErrors("createRoleName");
        new bootstrap.Modal(document.getElementById("createRoleModal")).show();
    });

document.getElementById("createRoleBtn").addEventListener("click", async () => {
    clearAllErrors("createRoleName");

    const btn = document.getElementById("createRoleBtn");
    const btnText = document.getElementById("createBtnText");
    const spinner = document.getElementById("createBtnSpinner");

    btn.disabled = true;
    btnText.textContent = "Creating...";
    spinner.classList.remove("d-none");

    try {
        const res = await authFetch(API_BASE, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
            },
            body: JSON.stringify({
                name: document.getElementById("createRoleName").value,
                permissions: getCheckedPermissions("createPermissionsBox"),
            }),
        });
        const json = await res.json();

        if (!json.status) {
            if (json.errors?.name)
                setFieldError("createRoleName", json.errors.name[0]);
            else showToast(json.message, "danger");
            return;
        }

        bootstrap.Modal.getInstance(
            document.getElementById("createRoleModal"),
        ).hide();
        showToast(json.message, "success");
        loadRoles(1);
    } catch (err) {
        console.error(err);
        showToast("Something went wrong.", "danger");
    } finally {
        btn.disabled = false;
        btnText.textContent = "Create Role";
        spinner.classList.add("d-none");
    }
});

// ── Edit Modal ────────────────────────────────────────────────────
async function openEditModal(id) {
    const role = rolesById[id];
    if (!role) {
        showToast("Role not found. Please refresh the page.", "danger");
        return;
    }

    await fetchPermissions();
    document.getElementById("editRoleId").value = role.id;
    document.getElementById("editRoleNameInput").value = role.name;
    clearAllErrors("editRoleNameInput");
    renderPermissionBoxes(
        "editPermissionsBox",
        (role.permissions || []).map((p) => p.id),
    );
    new bootstrap.Modal(document.getElementById("editRoleModal")).show();
}

document.getElementById("editRoleBtn").addEventListener("click", async () => {
    const id = document.getElementById("editRoleId").value;
    clearAllErrors("editRoleNameInput");

    const btn = document.getElementById("editRoleBtn");
    const btnText = document.getElementById("editBtnText");
    const spinner = document.getElementById("editBtnSpinner");

    btn.disabled = true;
    btnText.textContent = "Saving...";
    spinner.classList.remove("d-none");

    try {
        const res = await authFetch(`${API_BASE}/${id}`, {
            method: "PUT",
            headers: {
                "Content-Type": "application/json",
            },
            body: JSON.stringify({
                name: document.getElementById("editRoleNameInput").value,
                permissions: getCheckedPermissions("editPermissionsBox"),
            }),
        });
        const json = await res.json();

        if (!json.status) {
            if (json.errors?.name)
                setFieldError("editRoleNameInput", json.errors.name[0]);
            else showToast(json.message, "danger");
            return;
        }

        bootstrap.Modal.getInstance(
            document.getElementById("editRoleModal"),
        ).hide();
        showToast(json.message, "success");
        loadRoles(currentPage);
    } catch (err) {
        console.error(err);
        showToast("Something went wrong.", "danger");
    } finally {
        btn.disabled = false;
        btnText.textContent = "Save Changes";
        spinner.classList.add("d-none");
    }
});

// ── Delete Modal ──────────────────────────────────────────────────
function openDeleteModal(id, name) {
    document.getElementById("deleteRoleId").value = id;
    document.getElementById("deleteRoleName").textContent = name;

    const errBox = document.getElementById("deleteModalError");
    errBox.classList.add("d-none");
    document.getElementById("deleteModalErrorText").textContent = "";

    new bootstrap.Modal(document.getElementById("deleteRoleModal")).show();
}

document.getElementById("deleteRoleBtn").addEventListener("click", async () => {
    const id = document.getElementById("deleteRoleId").value;
    const errBox = document.getElementById("deleteModalError");
    const errText = document.getElementById("deleteModalErrorText");
    const btn = document.getElementById("deleteRoleBtn");
    const btnText = document.getElementById("deleteBtnText");
    const spinner = document.getElementById("deleteBtnSpinner");

    errBox.classList.add("d-none");
    btn.disabled = true;
    btnText.innerHTML = "Deleting...";
    spinner.classList.remove("d-none");

    try {
        const res = await authFetch(`${API_BASE}/${id}`, {
            method: "DELETE",
        });
        const json = await res.json();

        if (!json.status) {
            errText.textContent = json.message;
            errBox.classList.remove("d-none");
            return;
        }

        bootstrap.Modal.getInstance(
            document.getElementById("deleteRoleModal"),
        ).hide();
        showToast(json.message, "success");
        loadRoles(currentPage > 1 ? currentPage - 1 : 1);
    } catch (err) {
        console.error(err);
        errText.textContent = "Something went wrong. Please try again.";
        errBox.classList.remove("d-none");
    } finally {
        btn.disabled = false;
        btnText.innerHTML = '<i class="bi bi-trash3 me-1"></i>Yes, Delete';
        spinner.classList.add("d-none");
    }
});

// ── Init ──────────────────────────────────────────────────────────
loadRoles();