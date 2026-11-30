document.addEventListener("DOMContentLoaded", function () {
  // Pagination and filter state

  let currentDepartment = "";
  let currentSearch = "";
  let currentStatus = "";
  let currentPage = 1;

  const PAGE_SIZE = 10;

  loadUsers();
  loadDepartments();
  loadRoles();

  function loadUsers(departmentId = "", page = 1) {
    currentDepartment = departmentId;
    currentPage = page;

    // Fetch all accounts, including inactive users.
    // Apply department, search, and status filters in JavaScript.
    const url = "../backend/get_all_users.php?include_inactive=1";

    fetch(url)
      .then((res) => res.json())
      .then((users) => {
        // Get the users table body
        const tbody = document.querySelector("#usersTable tbody");
        tbody.innerHTML = "";

        const searchTerm = currentSearch.trim().toLowerCase();

        const filteredUsers = (users || []).filter((user) => {
          // 1. Search by name or employee ID
          const fullName = [user.first_name, user.middle_name, user.last_name]
            .filter(Boolean)
            .join(" ")
            .toLowerCase();

          const employeeId = String(user.employee_id || "").toLowerCase();

          const matchesSearch =
            !searchTerm ||
            fullName.includes(searchTerm) ||
            employeeId.includes(searchTerm);

          // 2. Filter by department.
          // Supports users assigned to multiple departments.
          const departments = Array.isArray(user.departments)
            ? user.departments
            : [];

          const matchesDepartment =
            !currentDepartment ||
            departments.some(
              (department) =>
                String(department.id) === String(currentDepartment),
            ) ||
            String(user.department_id || "") === String(currentDepartment);

          // 3. Filter by active/inactive status
          const matchesStatus =
            !currentStatus ||
            String(user.status || "").toLowerCase() === currentStatus;

          return matchesSearch && matchesDepartment && matchesStatus;
        });

        if (filteredUsers.length === 0) {
          tbody.innerHTML = `<tr>
          <td colspan="6" class="text-center text-muted">No results found</td>
        </tr>`;
          renderPagination(0, 0);
          return;
        }

        // compute pagination
        const totalItems = filteredUsers.length;

        const totalPages = Math.max(1, Math.ceil(totalItems / PAGE_SIZE));

        // Prevent an invalid page after filtering
        currentPage = Math.min(currentPage, totalPages);

        const start = (currentPage - 1) * PAGE_SIZE;
        const end = start + PAGE_SIZE;

        const pagedUsers = filteredUsers.slice(start, end);

        pagedUsers.forEach((user) => {
          let image = user.profile_image
            ? `../${user.profile_image}`
            : "../assets/default-avatar.jpg";

          let statusChecked = user.status === "active" ? "checked" : "";

          // ✅ Handle multi-department array or legacy single department
          let departmentsDisplay = "-";
          if (Array.isArray(user.departments) && user.departments.length > 0) {
            departmentsDisplay = user.departments
              .map(
                (d) =>
                  `<span class="dept-badge bg-success text-white">${d.name}</span>`,
              )
              .join(" ");
          } else if (user.department_name) {
            departmentsDisplay = `<span class="dept-badge">${user.department_name}</span>`;
          }

          let row = `
          <tr>
            <td><img src="${image}" class="rounded-circle" width="50" height="50" style="object-fit:cover;"></td>
            <td>${user.first_name} ${user.middle_name || ""} ${
              user.last_name
            }</td>
            <td>${departmentsDisplay}</td>
            <td>${user.role}</td>
            <td class="text-center">
              <div class="form-check form-switch">
                <input class="form-check-input toggleStatus bg-success border-white" type="checkbox" data-id="${
                  user.id
                }" ${statusChecked}>
                <label>${user.status}</label>
              </div>
            </td>
            <td class="text-center">
              <button class="btn-user-action-edit editUserBtn" data-id="${
                user.id
              }">
                <i class="fa-solid fa-pen-to-square"></i>
              </button>
              <!--button class="btn-user-action-delete btn-danger deleteUserBtn" data-id="${
                user.id
              }">
                <i class="fa-solid fa-trash"></i-->
              </button>
              <button class="btn-user-action-reset btn-danger resetUserBtn" data-id="${
                user.id
              }">
                <i class="fa-solid fa-rotate-left"></i>
              </button>
            </td>
          </tr>`;
          tbody.insertAdjacentHTML("beforeend", row);
        });

        renderPagination(totalPages, totalItems);

        // Re-bind events
        document.querySelectorAll(".toggleStatus").forEach((toggle) => {
          toggle.addEventListener("change", function () {
            const userId = this.dataset.id;
            const newStatus = this.checked ? "active" : "inactive";
            const confirmMsg = `Are you sure you want to set this user as ${newStatus}?`;

            if (!confirm(confirmMsg)) {
              this.checked = !this.checked;
              return;
            }

            fetch("../backend/update_user_status.php", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({ id: userId, status: newStatus }),
            })
              .then((res) => res.json())
              .then((data) => {
                if (!data.success) {
                  alert("Failed to update status");
                  this.checked = !this.checked;
                } else {
                  loadUsers(currentDepartment, 1);
                }
              })
              .catch((err) => {
                console.error("Error:", err);
                this.checked = !this.checked;
              });
          });
        });

        //=================================
        // DELETE USER FUNCTION
        //=================================

        document.querySelectorAll(".deleteUserBtn").forEach((btn) => {
          btn.addEventListener("click", function () {
            if (!confirm("Are you sure you want to delete this user?")) return;
            fetch("../backend/delete_user.php", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({ id: this.dataset.id }),
            })
              .then((res) => res.json())
              .then((data) => {
                alert(data.success || data.error);
                if (data.success) loadUsers(currentDepartment, currentPage);
              });
          });
        });

        //=================================
        // RESET USER PASSWORD FUNCTION
        //=================================

        document.querySelectorAll(".resetUserBtn").forEach((btn) => {
          btn.addEventListener("click", function () {
            const userId = this.dataset.id;

            if (
              !confirm(
                "Are you sure you want to reset this user's password?\n\n" +
                  "The password will be reset to the default password.",
              )
            ) {
              return;
            }

            fetch("../backend/reset_user_password.php", {
              method: "POST",
              headers: {
                "Content-Type": "application/json",
              },
              body: JSON.stringify({
                id: userId,
              }),
            })
              .then((res) => res.json())
              .then((data) => {
                if (data.success) {
                  alert(data.success);
                } else {
                  alert(data.error || "Failed to reset password.");
                }
              })
              .catch((error) => {
                console.error("Reset password error:", error);
                alert("An error occurred while resetting the password.");
              });
          });
        });

        document.querySelectorAll(".editUserBtn").forEach((btn) => {
          btn.addEventListener("click", function () {
            openEditModal(this.dataset.id);
          });
        });
      });
  }

  function renderPagination(totalPages, totalItems) {
    const paginationEl = document.getElementById("pagination");
    if (!paginationEl) return;

    paginationEl.innerHTML = "";

    if (!totalItems) {
      paginationEl.innerHTML =
        '<li class="page-item disabled"><span class="page-link">No users</span></li>';
      return;
    }

    const prevLi = document.createElement("li");
    prevLi.className = `page-item ${currentPage === 1 ? "disabled" : ""}`;
    prevLi.innerHTML = `<a class="page-link" href="#">Previous</a>`;
    prevLi.addEventListener("click", (e) => {
      e.preventDefault();
      if (currentPage > 1) loadUsers(currentDepartment, currentPage - 1);
    });
    paginationEl.appendChild(prevLi);

    for (let p = 1; p <= totalPages; p++) {
      const li = document.createElement("li");
      li.className = `page-item ${p === currentPage ? "active" : ""}`;
      li.innerHTML = `<a class="page-link" href="#">${p}</a>`;
      li.addEventListener("click", (e) => {
        e.preventDefault();
        if (p !== currentPage) loadUsers(currentDepartment, p);
      });
      paginationEl.appendChild(li);
    }

    const nextLi = document.createElement("li");
    nextLi.className = `page-item ${currentPage === totalPages ? "disabled" : ""}`;
    nextLi.innerHTML = `<a class="page-link" href="#">Next</a>`;
    nextLi.addEventListener("click", (e) => {
      e.preventDefault();
      if (currentPage < totalPages)
        loadUsers(currentDepartment, currentPage + 1);
    });
    paginationEl.appendChild(nextLi);
  }
  function loadDepartments() {
    fetch("../backend/get_departments.php")
      .then((res) => res.json())
      .then((depts) => {
        // Populate filter select
        let filterSelect = document.getElementById("adminDepartmentFilter");
        filterSelect.innerHTML = `<option value="">All Departments</option>`;

        depts.forEach((d) => {
          filterSelect.innerHTML += `<option value="${d.id}">${d.name}</option>`;
        });
      });
  }

  /* =========================================
   USER ACCOUNT FILTER EVENTS
========================================= */

  // Department filter
  document
    .getElementById("adminDepartmentFilter")
    .addEventListener("change", function () {
      currentDepartment = this.value;
      loadUsers(currentDepartment, 1);
    });

  // Search by name or employee ID
  document
    .getElementById("userSearchInput")
    .addEventListener("input", function () {
      currentSearch = this.value;
      loadUsers(currentDepartment, 1);
    });

  // Active / Inactive filter
  document
    .getElementById("userStatusFilter")
    .addEventListener("change", function () {
      currentStatus = this.value;
      loadUsers(currentDepartment, 1);
    });

  function loadRoles() {
    fetch("../backend/get_roles.php")
      .then((res) => res.json())
      .then((roles) => {
        let select = document.getElementById("admin_edit_role");
        select.innerHTML = `<option value="">-- Select Role --</option>`;
        roles.forEach((r) => {
          select.innerHTML += `<option value="${r}">${r}</option>`;
        });
      });
  }

  //WORKING VERSION (CURRENT WITHOUT LEAVE)
  /*
  function openEditModal(userId) {
    fetch(`../backend/get_user_profile.php?id=${userId}`)
      .then((res) => res.json())
      .then((user) => {
        document.getElementById("admin_edit_user_id").value = userId;
        document.getElementById("admin_edit_first_name").value =
          user.first_name || "";
        document.getElementById("admin_edit_middle_name").value =
          user.middle_name || "";
        document.getElementById("admin_edit_last_name").value =
          user.last_name || "";
        document.getElementById("admin_edit_employee_id").value =
          user.employee_id || "";
        document.getElementById("admin_edit_email").value = user.email || "";
        document.getElementById("admin_edit_role").value = user.role || "";
        // After fetching user
        document.getElementById("admin_edit_current_photo").value =
          user.profile_image || ""; //NEW

        // ==== MULTI DEPARTMENT DROPDOWN WITH PRIMARY ====
        const departmentField = document.getElementById(
          "adminEditDepartmentField"
        );
        const departmentDropdown = document.getElementById(
          "adminEditDepartmentDropdown"
        );
        const hiddenInput = document.getElementById("admin_edit_departments");
        const dropdownBtn = departmentField.querySelector(".dropdown-toggle");

        departmentDropdown.innerHTML = "";
        hiddenInput.value = "";

        fetch("../backend/get_departments.php")
          .then((res) => res.json())
          .then((departments) => {
            departmentDropdown.innerHTML = departments
              .map(
                (d) => `
      <li class="d-flex align-items-center px-2">
        <label class="dropdown-item flex-grow-1 mb-0 px-2">
          <input type="checkbox" value="${d.id}" data-name="${d.name}" class="dept-checkbox me-2"> ${d.name}
        </label>
        <input type="radio" name="editPrimaryDept" value="${d.id}" class="dept-primary ms-4" title="Set Primary">
      </li>`
              )
              .join("");

            const userDeptIds = (user.departments || []).map((d) =>
              String(d.id)
            );
            const primaryDeptId = (user.departments || []).find(
              (d) => d.is_primary
            )?.id;

            departmentDropdown
              .querySelectorAll(".dept-checkbox")
              .forEach((checkbox) => {
                if (userDeptIds.includes(checkbox.value)) {
                  checkbox.checked = true;
                }
                checkbox.addEventListener("change", () => {
                  const radio = departmentDropdown.querySelector(
                    `.dept-primary[value="${checkbox.value}"]`
                  );
                  if (!checkbox.checked && radio.checked) {
                    radio.checked = false;
                  }
                  updateSelected();
                });
              });

            departmentDropdown
              .querySelectorAll(".dept-primary")
              .forEach((radio) => {
                if (String(radio.value) === String(primaryDeptId)) {
                  radio.checked = true;
                }
                radio.addEventListener("change", () => {
                  const checkbox = departmentDropdown.querySelector(
                    `.dept-checkbox[value="${radio.value}"]`
                  );
                  if (!checkbox.checked) checkbox.checked = true;
                  updateSelected();
                });
              });

            updateSelected();
          });

        function updateSelected() {
          const selectedCheckboxes = Array.from(
            departmentDropdown.querySelectorAll(".dept-checkbox:checked")
          );

          let selected = selectedCheckboxes.map((c) => {
            const deptId = c.value;
            const primaryRadio = departmentDropdown.querySelector(
              `.dept-primary[value="${deptId}"]`
            );
            return {
              id: deptId,
              primary: primaryRadio?.checked || false,
            };
          });

          hiddenInput.value = JSON.stringify(selected);

          const selectedNames = selectedCheckboxes.map((c) => {
            const deptId = c.value;
            const isPrimary = departmentDropdown.querySelector(
              `.dept-primary[value="${deptId}"]`
            ).checked;
            return c.dataset.name + (isPrimary ? " ⭐" : "");
          });

          if (selectedNames.length === 0) {
            dropdownBtn.innerHTML = "Select Departments";
          } else {
            dropdownBtn.innerHTML = selectedNames
              .map((n) => `<span class="dept-badge">${n}</span>`)
              .join(" ");
          }
        }

        let modal = new bootstrap.Modal(
          document.getElementById("editUserModal")
        );
        modal.show();
      });
  }
  */

  //TESTING VERSION WITH LEAVE (OPENING EDIT MODAL)
  function openEditModal(userId) {
    fetch(`../backend/get_user_profile.php?id=${userId}`)
      .then((res) => res.json())
      .then((user) => {
        document.getElementById("admin_edit_user_id").value = userId;
        document.getElementById("admin_edit_first_name").value =
          user.first_name || "";
        document.getElementById("admin_edit_middle_name").value =
          user.middle_name || "";
        document.getElementById("admin_edit_last_name").value =
          user.last_name || "";
        document.getElementById("admin_edit_employee_id").value =
          user.employee_id || "";
        document.getElementById("admin_edit_email").value = user.email || "";
        document.getElementById("admin_edit_role").value = user.role || "";

        // Current profile image
        document.getElementById("admin_edit_current_photo").value =
          user.profile_image || "";

        // ============================
        // ⭐ LOAD EXISTING LEAVE BALANCES ⭐
        // ============================
        document.getElementById("admin_edit_vacationLeave").value = parseFloat(
          user.vacationLeave || 0,
        ).toFixed(2);

        document.getElementById("admin_edit_sickLeave").value = parseFloat(
          user.sickLeave || 0,
        ).toFixed(2);

        document.getElementById("admin_edit_compLeave").value = parseFloat(
          user.compLeave || 0,
        ).toFixed(2);

        document.getElementById("admin_edit_emergencyLeave").value = parseFloat(
          user.emergencyLeave || 0,
        ).toFixed(2);

        // ============================
        //    MULTI-DEPARTMENT LOGIC
        // ============================

        const departmentField = document.getElementById(
          "adminEditDepartmentField",
        );
        const departmentDropdown = document.getElementById(
          "adminEditDepartmentDropdown",
        );
        const hiddenInput = document.getElementById("admin_edit_departments");
        const dropdownBtn = departmentField.querySelector(".dropdown-toggle");

        departmentDropdown.innerHTML = "";
        hiddenInput.value = "";

        fetch("../backend/get_departments.php")
          .then((res) => res.json())
          .then((departments) => {
            departmentDropdown.innerHTML = departments
              .map(
                (d) => `
          <li class="d-flex align-items-center px-2">
            <label class="dropdown-item flex-grow-1 mb-0 px-2">
              <input type="checkbox" value="${d.id}" data-name="${d.name}" class="dept-checkbox me-2"> ${d.name}
            </label>
            <input type="radio" name="editPrimaryDept" value="${d.id}" class="dept-primary ms-4" title="Set Primary">
          </li>`,
              )
              .join("");

            const userDeptIds = (user.departments || []).map((d) =>
              String(d.id),
            );
            const primaryDeptId = (user.departments || []).find(
              (d) => d.is_primary,
            )?.id;

            departmentDropdown
              .querySelectorAll(".dept-checkbox")
              .forEach((checkbox) => {
                if (userDeptIds.includes(checkbox.value)) {
                  checkbox.checked = true;
                }
                checkbox.addEventListener("change", () => {
                  const radio = departmentDropdown.querySelector(
                    `.dept-primary[value="${checkbox.value}"]`,
                  );
                  if (!checkbox.checked && radio.checked) {
                    radio.checked = false;
                  }
                  updateSelected();
                });
              });

            departmentDropdown
              .querySelectorAll(".dept-primary")
              .forEach((radio) => {
                if (String(radio.value) === String(primaryDeptId)) {
                  radio.checked = true;
                }
                radio.addEventListener("change", () => {
                  const checkbox = departmentDropdown.querySelector(
                    `.dept-checkbox[value="${radio.value}"]`,
                  );
                  if (!checkbox.checked) checkbox.checked = true;
                  updateSelected();
                });
              });

            updateSelected();
          });

        function updateSelected() {
          const selectedCheckboxes = Array.from(
            departmentDropdown.querySelectorAll(".dept-checkbox:checked"),
          );

          let selected = selectedCheckboxes.map((c) => {
            const deptId = c.value;
            const primaryRadio = departmentDropdown.querySelector(
              `.dept-primary[value="${deptId}"]`,
            );
            return {
              id: deptId,
              primary: primaryRadio?.checked || false,
            };
          });

          hiddenInput.value = JSON.stringify(selected);

          const selectedNames = selectedCheckboxes.map((c) => {
            const deptId = c.value;
            const isPrimary = departmentDropdown.querySelector(
              `.dept-primary[value="${deptId}"]`,
            ).checked;
            return c.dataset.name + (isPrimary ? " ⭐" : "");
          });

          if (selectedNames.length === 0) {
            dropdownBtn.innerHTML = "Select Departments";
          } else {
            dropdownBtn.innerHTML = selectedNames
              .map((n) => `<span class="dept-badge">${n}</span>`)
              .join(" ");
          }
        }

        let modal = new bootstrap.Modal(
          document.getElementById("editUserModal"),
        );
        modal.show();
      });
  }

  //WORKING VERSION
  /*
  document
    .getElementById("adminEditUserForm")
    .addEventListener("submit", function (e) {
      e.preventDefault();

      // Capture old primary before update
      const oldDepartments = JSON.parse(
        document.getElementById("admin_edit_departments").value || "[]"
      );
      const oldPrimary = (oldDepartments.find((d) => d.primary) || {}).id;
      const oldPrimaryName = oldPrimary
        ? document.querySelector(`.dept-checkbox[value="${oldPrimary}"]`)
            ?.dataset.name
        : null;

      let formData = new FormData();
      formData.append(
        "id",
        document.getElementById("admin_edit_user_id").value
      );
      formData.append(
        "first_name",
        document.getElementById("admin_edit_first_name").value
      );
      formData.append(
        "middle_name",
        document.getElementById("admin_edit_middle_name").value
      );
      formData.append(
        "last_name",
        document.getElementById("admin_edit_last_name").value
      );
      formData.append(
        "employee_id",
        document.getElementById("admin_edit_employee_id").value
      );
      formData.append(
        "email",
        document.getElementById("admin_edit_email").value
      );
      formData.append("role", document.getElementById("admin_edit_role").value);

      // departments (hidden JSON input)
      formData.append(
        "departments",
        document.getElementById("admin_edit_departments").value
      );

      let fileInput = document.getElementById("admin_edit_profile_image");
      let currentPhoto = document.getElementById(
        "admin_edit_current_photo"
      ).value;

      if (fileInput.files.length > 0) {
        // ✅ Only append if a new file is selected
        formData.append("profile_image", fileInput.files[0]);
      } else {
        // ✅ Send a separate flag/value so PHP knows to keep the old one
        formData.append("keep_existing_image", currentPhoto);
      }

      fetch("../backend/update_user_admin.php", {
        method: "POST",
        body: formData,
      })
        .then((res) => res.json())
        .then((data) => {
          if (data.success) {
            // Parse new primary from hidden input after update
            const newDepartments = JSON.parse(
              document.getElementById("admin_edit_departments").value || "[]"
            );
            const newPrimary = (newDepartments.find((d) => d.primary) || {}).id;
            const newPrimaryName = newPrimary
              ? document.querySelector(`.dept-checkbox[value="${newPrimary}"]`)
                  ?.dataset.name
              : null;

            let message = data.message || "User updated successfully.";
            if (
              oldPrimaryName &&
              newPrimaryName &&
              oldPrimaryName !== newPrimaryName
            ) {
              message += ` Changed primary department from ${oldPrimaryName} to ${newPrimaryName}.`;
            }

            alert(message);
            loadUsers();
            bootstrap.Modal.getInstance(
              document.getElementById("editUserModal")
            ).hide();
          } else {
            alert("Error: " + (data.message || "Update failed."));
          }
        })
        .catch((err) => {
          console.error("Update failed:", err);
          alert("Unexpected error occurred.");
        });
    });
    */

  //TESTING VERSION WITH LEAVE SAVING
  document
    .getElementById("adminEditUserForm")
    .addEventListener("submit", function (e) {
      e.preventDefault();

      const oldDepartments = JSON.parse(
        document.getElementById("admin_edit_departments").value || "[]",
      );
      const oldPrimary = (oldDepartments.find((d) => d.primary) || {}).id;
      const oldPrimaryName = oldPrimary
        ? document.querySelector(`.dept-checkbox[value="${oldPrimary}"]`)
            ?.dataset.name
        : null;

      let formData = new FormData();
      formData.append(
        "id",
        document.getElementById("admin_edit_user_id").value,
      );
      formData.append(
        "first_name",
        document.getElementById("admin_edit_first_name").value,
      );
      formData.append(
        "middle_name",
        document.getElementById("admin_edit_middle_name").value,
      );
      formData.append(
        "last_name",
        document.getElementById("admin_edit_last_name").value,
      );
      formData.append(
        "employee_id",
        document.getElementById("admin_edit_employee_id").value,
      );
      formData.append(
        "email",
        document.getElementById("admin_edit_email").value,
      );
      formData.append("role", document.getElementById("admin_edit_role").value);

      // departments
      formData.append(
        "departments",
        document.getElementById("admin_edit_departments").value,
      );

      // === PROFILE IMAGE ===
      let fileInput = document.getElementById("admin_edit_profile_image");
      let currentPhoto = document.getElementById(
        "admin_edit_current_photo",
      ).value;

      if (fileInput.files.length > 0) {
        formData.append("profile_image", fileInput.files[0]);
      } else {
        formData.append("keep_existing_image", currentPhoto);
      }

      // === NEW LEAVE FIELDS (DECIMAL) ===
      formData.append(
        "vacationLeave",
        parseFloat(document.getElementById("admin_edit_vacationLeave").value) ||
          0,
      );
      formData.append(
        "sickLeave",
        parseFloat(document.getElementById("admin_edit_sickLeave").value) || 0,
      );
      formData.append(
        "compLeave",
        parseFloat(document.getElementById("admin_edit_compLeave").value) || 0,
      );
      formData.append(
        "emergencyLeave",
        parseFloat(
          document.getElementById("admin_edit_emergencyLeave").value,
        ) || 0,
      );

      fetch("../backend/update_user_admin.php", {
        method: "POST",
        body: formData,
      })
        .then((res) => res.json())
        .then((data) => {
          if (data.success) {
            const newDepartments = JSON.parse(
              document.getElementById("admin_edit_departments").value || "[]",
            );
            const newPrimary = (newDepartments.find((d) => d.primary) || {}).id;
            const newPrimaryName = newPrimary
              ? document.querySelector(`.dept-checkbox[value="${newPrimary}"]`)
                  ?.dataset.name
              : null;

            let message = data.message || "User updated successfully.";
            if (
              oldPrimaryName &&
              newPrimaryName &&
              oldPrimaryName !== newPrimaryName
            ) {
              message += ` Changed primary department from ${oldPrimaryName} to ${newPrimaryName}.`;
            }

            alert(message);
            loadUsers();
            bootstrap.Modal.getInstance(
              document.getElementById("editUserModal"),
            ).hide();
          } else {
            alert("Error: " + (data.message || "Update failed."));
          }
        })
        .catch((err) => {
          console.error("Update failed:", err);
          alert("Unexpected error occurred.");
        });
    });
});

function toggleUserStatus(userId, currentStatus) {
  const newStatus = currentStatus === "active" ? "inactive" : "active";

  fetch("../backend/update_user_status.php", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ id: userId, status: newStatus }),
  })
    .then((res) => res.json())
    .then((data) => {
      if (data.success) {
        const toggle = document.querySelector(`#status-toggle-${userId}`);
        if (toggle) {
          toggle.checked = newStatus === "active";
          toggle.setAttribute("data-status", newStatus);
        }
        showToast(`Status updated: ${newStatus}`);
      } else {
        alert("Error: " + data.error);
      }
    })
    .catch((err) => console.error("Error:", err));
}
