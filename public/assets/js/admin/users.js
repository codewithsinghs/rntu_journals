const API_BASE = "/api/admin/users";
const META_API = "/api/admin/users/meta";
const ME_API = "/api/admin/users/me";
const DEPARTMENTS_API = "/api/admin/users/departments";

let currentPage = 1;
let currentSearch = "";
let currentPerPage = 10;
let searchTimer = null;
let allRoles = [];
let allDepartments = [];
let currentUserRoles = [];
let usersById = {}; // cache of the users on the current page (used by the edit + permissions modals)

// Selected values for the two multi-value fields, per modal ("create" / "edit")
const selectedDepartments = { create: [], edit: [] };
const selectedAreas = { create: [], edit: [] };

const ROLE_ASSIGN_RESTRICTIONS = {
    "super-admin": [],
    admin: ["super-admin"],
    editor: ["admin", "super-admin"],
    reviewer: ["admin", "super-admin"],
    author: ["admin", "super-admin"],
};

function getHiddenRoleNames() {
    if (!currentUserRoles.length) return new Set();
    const restrictionSets = currentUserRoles.map(
        (r) => new Set(ROLE_ASSIGN_RESTRICTIONS[r] || []),
    );

    const [first, ...rest] = restrictionSets;
    const intersection = new Set(
        [...first].filter((roleName) => rest.every((s) => s.has(roleName))),
    );

    return intersection;
}

function getVisibleRoles() {
    const hidden = getHiddenRoleNames();
    return allRoles.filter((r) => !hidden.has((r.name || "").toLowerCase()));
}

async function authFetch(url, options = {}) {
    options.credentials = "same-origin";
    options.headers = {
        "X-Requested-With": "XMLHttpRequest",
        Accept: "application/json",
        ...options.headers,
    };
    return fetch(url, options);
}

function escapeHtml(value) {
    return String(value ?? "")
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#39;");
}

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

function getChecked(containerId) {
    return [
        ...document.querySelectorAll(
            `#${containerId} input[type=checkbox]:checked`,
        ),
    ].map((cb) => parseInt(cb.value));
}

// ─── Array helpers ─────────────────────────────────────────────────
// Accepts an array, a JSON string, a comma separated string or null
// and always returns a clean array of unique, non-empty strings.
function toArray(value) {
    let list = [];

    if (Array.isArray(value)) {
        list = value;
    } else if (typeof value === "string" && value.trim()) {
        try {
            const parsed = JSON.parse(value);
            list = Array.isArray(parsed) ? parsed : [value];
        } catch (e) {
            list = value.split(",");
        }
    }

    return [...new Set(list.map((s) => String(s).trim()).filter(Boolean))];
}

// Renders an array as small chips for the table cell
function renderTagList(value) {
    const list = toArray(value);
    if (!list.length) return `<span class="adm-pill-muted">—</span>`;

    return `<div class="list-tags">${list
        .map((item) => `<span class="list-tag">${escapeHtml(item)}</span>`)
        .join("")}</div>`;
}

// ─── Reviewer rule: department + expertise are mandatory ───────────
function isReviewerSelected(containerId) {
    return [
        ...document.querySelectorAll(
            `#${containerId} input[type=checkbox]:checked`,
        ),
    ].some((cb) => (cb.dataset.name || "").toLowerCase() === "reviewer");
}

function toggleReviewerRequired(containerId, modalId) {
    const show = isReviewerSelected(containerId);
    document
        .querySelectorAll(`#${modalId} .reviewer-required`)
        .forEach((el) => el.classList.toggle("d-none", !show));
}

// prefix = "create" or "edit"
function validateReviewerFields(containerId, prefix) {
    if (!isReviewerSelected(containerId)) return true;

    let valid = true;
    if (!selectedDepartments[prefix].length) {
        setFieldError(
            `${prefix}Department`,
            "At least one department is required for the Reviewer role.",
        );
        valid = false;
    }
    if (!selectedAreas[prefix].length) {
        setFieldError(
            `${prefix}AreasOfExpertise`,
            "At least one area of research expertise is required for the Reviewer role.",
        );
        valid = false;
    }
    return valid;
}

// ─── Departments (multi-select dropdown) ───────────────────────────
async function fetchDepartments() {
    if (allDepartments.length) return;
    try {
        const res = await authFetch(DEPARTMENTS_API);
        const json = await res.json();
        if (json.status && Array.isArray(json.departments)) {
            allDepartments = json.departments;
        } else {
            showToast("Failed to load departments.", "danger");
        }
    } catch (err) {
        console.error("Failed to fetch departments", err);
        showToast("Failed to load departments.", "danger");
    }
}

// prefix = "create" or "edit"
function renderDepartmentDropdown(prefix, selected = []) {
    const list = document.getElementById(`${prefix}DepartmentList`);
    const hidden = document.getElementById(`${prefix}Department`);
    const label = document.getElementById(`${prefix}DepartmentLabel`);

    selected = toArray(selected);

    // keep old values that are not in the API list, so nothing is lost
    const options = [...allDepartments];
    selected.forEach((s) => {
        if (!options.includes(s)) options.push(s);
    });

    if (!options.length) {
        list.innerHTML = `<div class="text-muted text-center py-2">No departments available.</div>`;
    } else {
        list.innerHTML = options
            .map(
                (name) => `
                <label style="display:flex;align-items:center;gap:10px;padding:6px 8px;margin:0;width:100%;cursor:pointer;font-weight:400;">
                    <input class="dept-checkbox" type="checkbox"
                        value="${escapeHtml(name)}"
                        ${selected.includes(name) ? "checked" : ""}
                        style="width:16px;height:16px;min-width:16px;flex:0 0 16px;padding:0;margin:0;border:initial;background:none;box-shadow:none;appearance:auto;-webkit-appearance:checkbox;cursor:pointer;">
                    <span style="flex:1;text-align:left;">${escapeHtml(name)}</span>
                </label>`,
            )
            .join("");
    }

    const sync = () => {
        const chosen = [
            ...list.querySelectorAll(".dept-checkbox:checked"),
        ].map((cb) => cb.value);

        selectedDepartments[prefix] = chosen; // array sent to the API
        hidden.value = chosen.join(", "); // display / error anchor only
        label.textContent = chosen.length
            ? chosen.join(", ")
            : "Select departments";
    };

    list.querySelectorAll(".dept-checkbox").forEach((cb) =>
        cb.addEventListener("change", sync),
    );
    sync();
}

// ─── Areas of research expertise (tag input) ───────────────────────
function renderAreaChips(prefix) {
    const box = document.getElementById(`${prefix}AreasChips`);

    box.innerHTML = selectedAreas[prefix]
        .map(
            (item, i) => `
            <span class="area-chip">
                ${escapeHtml(item)}
                <button type="button" class="area-chip-remove" data-index="${i}"
                    aria-label="Remove ${escapeHtml(item)}">&times;</button>
            </span>`,
        )
        .join("");
}

function addAreas(prefix, raw) {
    const input = document.getElementById(`${prefix}AreasOfExpertise`);

    // allow pasting "A, B, C" in one go
    const items = String(raw)
        .split(",")
        .map((s) => s.trim())
        .filter(Boolean);

    items.forEach((item) => {
        const exists = selectedAreas[prefix].some(
            (s) => s.toLowerCase() === item.toLowerCase(),
        );
        if (!exists) selectedAreas[prefix].push(item);
    });

    input.value = "";
    if (items.length) clearAllErrors(`${prefix}AreasOfExpertise`);
    renderAreaChips(prefix);
}

function setAreas(prefix, values) {
    selectedAreas[prefix] = toArray(values);
    document.getElementById(`${prefix}AreasOfExpertise`).value = "";
    renderAreaChips(prefix);
}

// Any text still typed in the box (no Enter pressed) is added as a tag
function flushAreaInput(prefix) {
    const input = document.getElementById(`${prefix}AreasOfExpertise`);
    if (input.value.trim()) addAreas(prefix, input.value);
}

function initAreaInput(prefix) {
    const input = document.getElementById(`${prefix}AreasOfExpertise`);
    const chips = document.getElementById(`${prefix}AreasChips`);

    input.addEventListener("keydown", (e) => {
        if (e.key === "Enter" || e.key === ",") {
            e.preventDefault();
            addAreas(prefix, input.value);
        } else if (
            e.key === "Backspace" &&
            !input.value &&
            selectedAreas[prefix].length
        ) {
            selectedAreas[prefix].pop();
            renderAreaChips(prefix);
        }
    });

    input.addEventListener("blur", () => flushAreaInput(prefix));

    chips.addEventListener("click", (e) => {
        const btn = e.target.closest(".area-chip-remove");
        if (!btn) return;
        selectedAreas[prefix].splice(parseInt(btn.dataset.index), 1);
        renderAreaChips(prefix);
    });
}

initAreaInput("create");
initAreaInput("edit");

async function fetchMeta() {
    const tasks = [];

    if (!allRoles.length) {
        tasks.push(
            authFetch(META_API)
                .then((res) => res.json())
                .then((json) => {
                    if (json.status) allRoles = json.roles;
                })
                .catch((err) => console.error("Failed to fetch meta", err)),
        );
    }

    if (!currentUserRoles.length) {
        tasks.push(
            authFetch(ME_API)
                .then((res) => res.json())
                .then((json) => {
                    if (json.status) {
                        currentUserRoles = (json.roles || []).map((r) =>
                            r.toLowerCase(),
                        );
                    }
                })
                .catch((err) =>
                    console.error("Failed to fetch current user roles", err),
                ),
        );
    }

    tasks.push(fetchDepartments());

    await Promise.all(tasks);
}

function renderRoleCheckboxes(containerId, checkedIds = []) {
    const box = document.getElementById(containerId);
    const roles = getVisibleRoles();
    const modalId =
        containerId === "createRolesBox" ? "createUserModal" : "editUserModal";

    if (!roles.length) {
        box.innerHTML = `<div class="col-12 text-muted text-center py-2">No roles available.</div>`;
        toggleReviewerRequired(containerId, modalId);
        return;
    }
    box.innerHTML = roles
        .map(
            (role) => `
                <div class="col-md-3 mb-1">
                    <div class="form-check">
                        <input class="form-check-input role-checkbox" type="checkbox"
                            value="${role.id}" id="${containerId}_${role.id}"
                            data-container="${containerId}"
                            data-name="${escapeHtml(role.name)}"
                            ${checkedIds.includes(role.id) ? "checked" : ""}>
                        <label class="form-check-label" for="${containerId}_${role.id}">${escapeHtml(role.name)}</label>
                    </div>
                </div>
            `,
        )
        .join("");

    box.querySelectorAll(".role-checkbox").forEach((cb) => {
        cb.addEventListener("change", () => {
            toggleReviewerRequired(containerId, modalId);
            if (containerId === "editRolesBox") updatePermissionsPreview();
        });
    });

    toggleReviewerRequired(containerId, modalId);

    if (containerId === "editRolesBox") {
        updatePermissionsPreview();
    }
}

function updatePermissionsPreview() {
    const checkedRoleIds = getChecked("editRolesBox");
    const preview = document.getElementById("rolePermsPreview");
    const wrap = document.getElementById("rolePermsPreviewWrap");

    const permsMap = {};
    allRoles
        .filter((r) => checkedRoleIds.includes(r.id))
        .forEach((r) =>
            (r.permissions || []).forEach((p) => (permsMap[p.id] = p.name)),
        );

    const perms = Object.values(permsMap);

    if (!perms.length) {
        wrap.style.display = "none";
        return;
    }

    wrap.style.display = "block";
    preview.innerHTML = perms
        .map((name) => `<span class="green-btn">${escapeHtml(name)}</span>`)
        .join("");
}

// ─── Permissions helpers ───────────────────────────────────────────
// Unique permission names a user inherits from all of their roles
function getUserPermissions(user) {
    const permsMap = {};
    (user.roles || []).forEach((r) =>
        (r.permissions || []).forEach((p) => (permsMap[p.id] = p.name)),
    );
    return Object.values(permsMap);
}

// Table cell: first permission + a "+N" button that opens the modal
function renderPermissionsCell(user) {
    const perms = getUserPermissions(user);

    if (!perms.length) {
        return `<span class="adm-pill-muted">None</span>`;
    }

    const first = `<span class="green-btn">${escapeHtml(perms[0])}</span>`;
    const more =
        perms.length > 1
            ? `<button type="button" class="perm-more-btn"
                    onclick="openPermissionsModal(${user.id})"
                    title="Show all ${perms.length} permissions">+${perms.length - 1}</button>`
            : "";

    return `<div class="perm-list">${first}${more}</div>`;
}

function openPermissionsModal(id) {
    const user = usersById[id];
    if (!user) {
        showToast("User not found. Please refresh the page.", "danger");
        return;
    }

    const perms = getUserPermissions(user);

    document.getElementById("permModalUserName").textContent = user.name;
    document.getElementById("permModalCount").textContent = perms.length;
    document.getElementById("permModalList").innerHTML = perms.length
        ? perms
              .map((n) => `<span class="green-btn">${escapeHtml(n)}</span>`)
              .join("")
        : `<span class="adm-pill-muted">None</span>`;

    bootstrap.Modal.getOrCreateInstance(
        document.getElementById("permissionsModal"),
    ).show();
}

async function loadUsers(page = 1) {
    currentPage = page;

    const params = new URLSearchParams({
        page: currentPage,
        per_page: currentPerPage,
    });
    if (currentSearch.trim()) params.append("search", currentSearch.trim());

    const tbody = document.getElementById("usersTableBody");
    tbody.innerHTML = `<tr><td colspan="8" class="text-center text-muted py-4">Loading…</td></tr>`;

    try {
        const res = await authFetch(`${API_BASE}?${params}`);
        const json = await res.json();

        if (!json.status || !json.data.length) {
            usersById = {};
            tbody.innerHTML = `<tr><td colspan="8" class="text-center text-muted py-4">No users found.</td></tr>`;
            document.getElementById("paginationInfo").textContent =
                "Showing 0 to 0 of 0 entries";
            document.getElementById("paginationLinks").innerHTML = "";
            return;
        }

        const { current_page, last_page, per_page, total } = json.meta;
        const from = (current_page - 1) * per_page + 1;
        const to = Math.min(current_page * per_page, total);

        usersById = {};
        json.data.forEach((u) => (usersById[u.id] = u));

        tbody.innerHTML = json.data
            .map((user, index) => {
                const roleBadges = user.roles.length
                    ? user.roles
                          .map(
                              (r) =>
                                  `<span class="edit-btn">${escapeHtml(r.name)}</span>`,
                          )
                          .join("")
                    : `<span class="adm-pill-muted">No roles</span>`;

                const permBadges = renderPermissionsCell(user);

                const department = renderTagList(user.department);
                const areas = renderTagList(user.areas_of_research_expertise);

                return `
                    <tr>
                        <td>${(currentPage - 1) * currentPerPage + index + 1}</td>
                        <td>${escapeHtml(user.name)}</td>
                        <td>${escapeHtml(user.email)}</td>
                        <td style="text-wrap-mode: wrap;">${department}</td>
                        <td style="text-wrap-mode: wrap;">${areas}</td>
                        <td>${roleBadges}</td>
                        <td class="perm-cell">${permBadges}</td>
                        <td>
                            <div class="d-flex">
                                <button class="edit-btn" onclick="openEditModal(${user.id})">Edit</button>
                                <button class="delete-btn" data-name="${escapeHtml(user.name)}"
                                    onclick="openDeleteModal(${user.id}, this.dataset.name)">Delete</button>
                            </div>
                        </td>
                    </tr>
                `;
            })
            .join("");

        document.getElementById("paginationInfo").textContent =
            `Showing ${from}–${to} of ${total} users`;
        renderPagination(current_page, last_page);
    } catch (err) {
        console.error(err);
        tbody.innerHTML = `<tr><td colspan="8" class="text-center text-danger py-4">Failed to load users.</td></tr>`;
        showToast("Failed to load users.", "danger");
    }
}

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
                loadUsers(page);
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

document.getElementById("searchInput").addEventListener("input", (e) => {
    clearTimeout(searchTimer);
    currentSearch = e.target.value;
    searchTimer = setTimeout(() => loadUsers(1), 400);
});
document.getElementById("clearSearch").addEventListener("click", () => {
    document.getElementById("searchInput").value = "";
    currentSearch = "";
    loadUsers(1);
});

document.getElementById("perPageSelect").addEventListener("change", (e) => {
    currentPerPage = parseInt(e.target.value);
    loadUsers(1);
});

// Maps API error keys (e.g. "department" or "department.0") to field ids
function showFieldErrors(errors, map) {
    let shown = false;
    Object.entries(errors).forEach(([field, msgs]) => {
        const key = field.split(".")[0];
        if (map[key]) {
            setFieldError(map[key], msgs[0]);
            shown = true;
        }
    });
    return shown;
}

// ─── CREATE ────────────────────────────────────────────────────────
const CREATE_FIELD_IDS = [
    "createName",
    "createEmail",
    "createPassword",
    "createDepartment",
    "createAreasOfExpertise",
];

document
    .getElementById("openCreateModalBtn")
    .addEventListener("click", async () => {
        await fetchMeta();
        clearAllErrors(...CREATE_FIELD_IDS);
        [...CREATE_FIELD_IDS, "createPasswordConfirm"].forEach(
            (id) => (document.getElementById(id).value = ""),
        );
        setAreas("create", []);
        renderRoleCheckboxes("createRolesBox", []);
        renderDepartmentDropdown("create", []);
        new bootstrap.Modal(document.getElementById("createUserModal")).show();
    });

document.getElementById("createUserBtn").addEventListener("click", async () => {
    clearAllErrors(...CREATE_FIELD_IDS);

    // pick up any area still typed in the box
    flushAreaInput("create");

    // Client-side check: department + expertise are mandatory for Reviewer
    if (!validateReviewerFields("createRolesBox", "create")) {
        return;
    }

    const btn = document.getElementById("createUserBtn");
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
                name: document.getElementById("createName").value,
                email: document.getElementById("createEmail").value,
                password: document.getElementById("createPassword").value,
                password_confirmation: document.getElementById(
                    "createPasswordConfirm",
                ).value,
                department: selectedDepartments.create,
                areas_of_research_expertise: selectedAreas.create,
                roles: getChecked("createRolesBox"),
            }),
        });
        const json = await res.json();

        if (!json.status) {
            if (json.errors) {
                const shown = showFieldErrors(json.errors, {
                    name: "createName",
                    email: "createEmail",
                    password: "createPassword",
                    department: "createDepartment",
                    areas_of_research_expertise: "createAreasOfExpertise",
                });
                if (!shown) showToast(json.message, "danger");
            } else {
                showToast(json.message, "danger");
            }
            return;
        }

        bootstrap.Modal.getInstance(
            document.getElementById("createUserModal"),
        ).hide();
        showToast(json.message, "success");
        loadUsers(1);
    } catch (err) {
        console.error(err);
        showToast("Something went wrong.", "danger");
    } finally {
        btn.disabled = false;
        btnText.textContent = "Create User";
        spinner.classList.add("d-none");
    }
});

// ─── EDIT ──────────────────────────────────────────────────────────
const EDIT_FIELD_IDS = ["editDepartment", "editAreasOfExpertise"];

async function openEditModal(id) {
    const user = usersById[id];
    if (!user) {
        showToast("User not found. Please refresh the page.", "danger");
        return;
    }

    await fetchMeta();
    clearAllErrors(...EDIT_FIELD_IDS);

    document.getElementById("editUserId").value = user.id;
    document.getElementById("editUserName").textContent = user.name;
    document.getElementById("rolePermsPreviewWrap").style.display = "none";

    setAreas("edit", user.areas_of_research_expertise);
    renderRoleCheckboxes(
        "editRolesBox",
        user.roles.map((r) => r.id),
    );
    renderDepartmentDropdown("edit", user.department);
    new bootstrap.Modal(document.getElementById("editUserModal")).show();
}

document.getElementById("editUserBtn").addEventListener("click", async () => {
    clearAllErrors(...EDIT_FIELD_IDS);

    // pick up any area still typed in the box
    flushAreaInput("edit");

    // Client-side check: department + expertise are mandatory for Reviewer
    if (!validateReviewerFields("editRolesBox", "edit")) {
        return;
    }

    const id = document.getElementById("editUserId").value;
    const btn = document.getElementById("editUserBtn");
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
                department: selectedDepartments.edit,
                areas_of_research_expertise: selectedAreas.edit,
                roles: getChecked("editRolesBox"),
            }),
        });
        const json = await res.json();

        if (!json.status) {
            if (json.errors) {
                const shown = showFieldErrors(json.errors, {
                    department: "editDepartment",
                    areas_of_research_expertise: "editAreasOfExpertise",
                });
                if (!shown) showToast(json.message, "danger");
            } else {
                showToast(json.message, "danger");
            }
            return;
        }

        bootstrap.Modal.getInstance(
            document.getElementById("editUserModal"),
        ).hide();
        showToast(json.message, "success");
        loadUsers(currentPage);
    } catch (err) {
        console.error(err);
        showToast("Something went wrong.", "danger");
    } finally {
        btn.disabled = false;
        btnText.textContent = "Save Changes";
        spinner.classList.add("d-none");
    }
});

// ─── DELETE ────────────────────────────────────────────────────────
function openDeleteModal(id, name) {
    document.getElementById("deleteUserId").value = id;
    document.getElementById("deleteUserName").textContent = name;

    const errBox = document.getElementById("deleteModalError");
    errBox.classList.add("d-none");
    document.getElementById("deleteModalErrorText").textContent = "";

    new bootstrap.Modal(document.getElementById("deleteUserModal")).show();
}

document.getElementById("deleteUserBtn").addEventListener("click", async () => {
    const id = document.getElementById("deleteUserId").value;
    const errBox = document.getElementById("deleteModalError");
    const errText = document.getElementById("deleteModalErrorText");
    const btn = document.getElementById("deleteUserBtn");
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
            document.getElementById("deleteUserModal"),
        ).hide();
        showToast(json.message, "success");
        loadUsers(currentPage > 1 ? currentPage - 1 : 1);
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

loadUsers();