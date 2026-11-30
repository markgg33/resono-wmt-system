//WORKING VERSION
/*
// ============================================
// 📋 UNIFIED TASK INSERTION TABLE (Requests + History)
// ============================================
document.addEventListener("DOMContentLoaded", function () {
  const tableBody = document.getElementById("task-insertion-table");
  const paginationContainer = document.getElementById("task-pagination");
  const searchInput = document.getElementById("searchRequest");
  const statusFilter = document.getElementById("filterStatus");

  let currentPage = 1;
  const limit = 10;

  // ============================================
  // 🧭 GET CURRENT ROLE FROM HIDDEN INPUT OR GLOBAL VARIABLE
  // ============================================
  // Make sure your PHP page includes something like:
  // <script>const USER_ROLE = "<?= strtolower($_SESSION['role']); ?>";</script>
  const userRole = typeof USER_ROLE !== "undefined" ? USER_ROLE : "user";

  // Utility
  function formatTimeHHMM(timeStr) {
    if (!timeStr || timeStr === "--") return "--";
    const [h, m] = timeStr.split(":");
    return `${h.padStart(2, "0")}:${m.padStart(2, "0")}`;
  }

  function getStatusClass(status) {
    switch (status.toLowerCase()) {
      case "approved":
        return "bg-success";
      case "rejected":
        return "bg-danger";
      default:
        return "bg-warning text-dark";
    }
  }

  // ============================================
  // 🔍 LOAD DATA FUNCTION
  // ============================================
  function loadTaskInsertions(page = 1, search = "", status = "All") {
    tableBody.innerHTML = `<tr><td colspan="10" class="text-center text-muted">Loading...</td></tr>`;

    fetch(
      `../backend/dtr-requests/get_task_insertion_request.php?page=${page}&limit=${limit}&search=${encodeURIComponent(
        search
      )}&status=${encodeURIComponent(status)}`
    )
      .then((res) => res.json())
      .then((data) => {
        tableBody.innerHTML = "";

        if (!data.success || !data.requests?.length) {
          tableBody.innerHTML = `<tr><td colspan="10" class="text-center text-muted">No task insertion records found.</td></tr>`;
          paginationContainer.innerHTML = "";
          return;
        }

        data.requests.forEach((req) => {
          const processedBy = req.processed_by_name?.trim() || "-";
          const processedAt = req.processed_at
            ? new Date(req.processed_at).toLocaleString()
            : "-";
          const start = req.start_time ? formatTimeHHMM(req.start_time) : "-";
          const end = req.end_time ? formatTimeHHMM(req.end_time) : "-";

          // ============================================
          // 🧩 CREATE TABLE ROW
          // ============================================
          const tr = document.createElement("tr");
          tr.innerHTML = `
            <td><span class="badge bg-success">${
              req.request_uid || "-"
            }</span></td>
            <td>${req.date || "-"}</td>
            <td>${req.work_mode || "-"}</td>
            <td>${req.task_desc || "-"}</td>
            <td>${start}</td>
            <td>${end}</td>
            <td><span class="badge ${getStatusClass(req.status)}">${
            req.status
          }</span></td>
            <td>${req.requester_name || "-"}</td>
            <td>${processedBy}<br><small class="text-muted">${processedAt}</small></td>
            <td class="text-center action-cell"></td>
          `;

          // ============================================
          // 👁️ CONDITIONAL VIEW BUTTON (only for non-user roles)
          // ============================================
          if (["admin", "supervisor", "hr", "executive"].includes(userRole)) {
            const btn = document.createElement("button");
            btn.className = "btn btn-success btn-sm view-btn";
            btn.innerHTML = `<i class="bi bi-eye"></i> View`;
            btn.addEventListener("click", () => {
              viewRequest(req.request_uid);
            });
            tr.querySelector(".action-cell").appendChild(btn);
          }

          tableBody.appendChild(tr);
        });

        renderPagination(data.total, data.page, data.limit);
      })
      .catch((err) => {
        console.error("Error loading task insertion records:", err);
        tableBody.innerHTML = `<tr><td colspan="10" class="text-center text-danger">Error loading data.</td></tr>`;
      });
  }

  // ============================================
  // 📄 PAGINATION BUTTONS
  // ============================================
  function renderPagination(total, page, limit) {
    paginationContainer.innerHTML = "";
    const totalPages = Math.ceil(total / limit);

    for (let i = 1; i <= totalPages; i++) {
      const btn = document.createElement("button");
      btn.className = `btn btn-sm ${
        i === page ? "btn-success" : "btn-outline-success"
      } m-1`;
      btn.textContent = i;
      btn.addEventListener("click", () => {
        currentPage = i;
        loadTaskInsertions(currentPage, searchInput.value, statusFilter.value);
      });
      paginationContainer.appendChild(btn);
    }
  }

  // ============================================
  // 🔎 FILTER EVENTS
  // ============================================
  searchInput.addEventListener("input", () => {
    currentPage = 1;
    loadTaskInsertions(currentPage, searchInput.value, statusFilter.value);
  });

  statusFilter.addEventListener("change", () => {
    currentPage = 1;
    loadTaskInsertions(currentPage, searchInput.value, statusFilter.value);
  });

  // ============================================
  // 🚀 INITIAL LOAD
  // ============================================
  loadTaskInsertions(currentPage, "", "Pending");
});*/

//NEW WORKING VERSION
// ============================================
// 🌐 GLOBAL HELPERS (Accessible Everywhere)
// ============================================

//WORKING VERSION OF TIME FORMAT
/*
function formatTimeHHMM(timeStr) {
  if (!timeStr || timeStr === "--") return "--";
  const [h, m] = timeStr.split(":");
  return `${h.padStart(2, "0")}:${m.padStart(2, "0")}`;
}*/

function formatTimeHHMM(timeStr) {
  if (
    !timeStr ||
    timeStr === "--" ||
    timeStr === "0000-00-00 00:00" ||
    timeStr === "0000-00-00 00:00:00"
  )
    return "--";

  // If datetime string (e.g. 2025-11-06 13:30:00)
  if (timeStr.includes(" ")) {
    const [, timePart] = timeStr.split(" ");
    const [h, m] = timePart.split(":");
    return `${h.padStart(2, "0")}:${m.padStart(2, "0")}`;
  }

  // If plain HH:MM string
  const [h, m] = timeStr.split(":");
  return `${h.padStart(2, "0")}:${m.padStart(2, "0")}`;
}

function getStatusClass(status) {
  switch (status.toLowerCase()) {
    case "approved":
      return "bg-success";
    case "rejected":
      return "bg-danger";
    default:
      return "bg-warning text-dark";
  }
}

function formatDateTime(datetime) {
  if (!datetime) return "N/A";
  const date = new Date(datetime);
  return date.toLocaleString("en-PH", {
    dateStyle: "medium",
    timeStyle: "short",
  });
}

// ============================================
// EDIT TASK INSERTION DOM CONTENT
// ============================================

document.addEventListener("DOMContentLoaded", function () {
  const editModal = document.getElementById("editTaskInsertionModal");

  if (!editModal) return;

  editModal.addEventListener("hidden.bs.modal", function () {
    const alertDiv = document.getElementById("editTaskInsertionAlert");

    if (alertDiv) {
      alertDiv.textContent = "";
      alertDiv.className = "alert d-none";
    }
  });
});

// ============================================
// 📋 UNIFIED TASK INSERTION TABLE (Requests + History)
// ============================================
document.addEventListener("DOMContentLoaded", function () {
  const tableBody = document.getElementById("task-insertion-table");
  const paginationContainer = document.getElementById("task-pagination");
  const searchInput = document.getElementById("searchRequest");
  const statusFilter = document.getElementById("filterStatus");

  let currentPage = 1;
  const limit = 10;

  const userRole = typeof USER_ROLE !== "undefined" ? USER_ROLE : "user";

  document.addEventListener("reloadTaskInsertions", function () {
    currentPage = 1;

    loadTaskInsertions(currentPage, searchInput.value, statusFilter.value);
  });

  // ============================================
  // 🔍 LOAD DATA FUNCTION
  // ============================================
  function loadTaskInsertions(page = 1, search = "", status = "All") {
    tableBody.innerHTML = `<tr><td colspan="10" class="text-center text-muted">Loading...</td></tr>`;

    fetch(
      `../backend/dtr-requests/get_task_insertion_request.php?page=${page}&limit=${limit}&search=${encodeURIComponent(search)}&status=${encodeURIComponent(status)}`,
    )
      .then(async (response) => {
        // A normal fetch() response supports text().
        const responseText = await response.text();

        let data;

        try {
          data = JSON.parse(responseText);
        } catch (error) {
          console.error("Invalid JSON from task insertion backend:", {
            httpStatus: response.status,
            responseText: responseText,
          });

          throw new Error(`Invalid JSON response (HTTP ${response.status}).`);
        }

        if (!response.ok) {
          console.error("Task insertion backend returned an error:", data);

          throw new Error(data.message || `HTTP ${response.status}`);
        }

        return data;
      })
      .then((data) => {
        // KEEP YOUR EXISTING TABLE-RENDERING CODE HERE.
        tableBody.innerHTML = "";

        if (!data.success || !data.requests?.length) {
          tableBody.innerHTML = `<tr><td colspan="10" class="text-center text-muted">No task insertion records found.</td></tr>`;
          paginationContainer.innerHTML = "";
          return;
        }

        data.requests.forEach((req) => {
          const processedBy = req.processed_by_name?.trim() || "-";
          const processedAt = req.processed_at
            ? new Date(req.processed_at).toLocaleString()
            : "-";
          const start = req.start_time ? formatTimeHHMM(req.start_time) : "-";
          const end = req.end_time ? formatTimeHHMM(req.end_time) : "-";

          const tr = document.createElement("tr");
          tr.innerHTML = `
            <td><span class="badge bg-success">${
              req.request_uid || "-"
            }</span></td>
            <td>${req.date || "-"}</td>
            <td>${req.work_mode || "-"}</td>
            <td>${req.task_desc || "-"}</td>
            <td>${start}</td>
            <td>${end}</td>
            <td><span class="badge ${getStatusClass(req.status)}">${
              req.status
            }</span></td>
            <td>${req.requester_name || "-"}</td>
            <td>${processedBy}<br><small class="text-muted">${processedAt}</small></td>
            <td class="text-center action-cell"></td>
          `;

          // 👁️ Add "View" button for all roles
          const viewBtn = document.createElement("button");
          viewBtn.className = "btn btn-success btn-sm me-1";
          viewBtn.innerHTML = `<i class="bi bi-eye"></i> View`;
          viewBtn.addEventListener("click", () => {
            viewRequest(req.request_uid);
          });
          tr.querySelector(".action-cell").appendChild(viewBtn);

          // ✏️ Add "Edit" button for pending requests (role-based access handled in modal)
          if (req.status === "Pending") {
            const editBtn = document.createElement("button");
            editBtn.className = "btn btn-warning btn-sm";
            editBtn.innerHTML = `<i class="bi bi-pencil"></i> Edit`;
            editBtn.addEventListener("click", () => {
              editRequest(req.request_uid);
            });
            tr.querySelector(".action-cell").appendChild(editBtn);
          }

          tableBody.appendChild(tr);
        });

        renderPagination(data.total, data.page, data.limit);
      })
      .catch((err) => {
        console.error("Error loading task insertion records:", err);
        tableBody.innerHTML = `<tr><td colspan="10" class="text-center text-danger">Error loading data.</td></tr>`;
      });
  }

  // ============================================
  // 📄 PAGINATION BUTTONS
  // ============================================
  function renderPagination(total, page, limit) {
    if (!paginationContainer) return;

    paginationContainer.innerHTML = "";
    const totalPages = Math.ceil(total / limit);
    if (totalPages <= 1) return;

    const maxVisible = 5;
    let startPage = Math.max(1, page - 2);
    let endPage = Math.min(totalPages, startPage + maxVisible - 1);

    if (endPage - startPage + 1 < maxVisible) {
      startPage = Math.max(1, endPage - maxVisible + 1);
    }

    const addPageButton = (pageNumber) => {
      const btn = document.createElement("button");
      btn.className = `btn btn-sm ${
        pageNumber === page ? "btn-success" : "btn-outline-success"
      } m-1`;
      btn.textContent = pageNumber;
      btn.addEventListener("click", () => {
        currentPage = pageNumber;
        loadTaskInsertions(currentPage, searchInput.value, statusFilter.value);
      });
      paginationContainer.appendChild(btn);
    };

    if (page > 1) {
      const prevBtn = document.createElement("button");
      prevBtn.className = "btn btn-sm btn-outline-success m-1";
      prevBtn.textContent = "Previous";
      prevBtn.addEventListener("click", () => {
        if (currentPage > 1) {
          currentPage -= 1;
          loadTaskInsertions(
            currentPage,
            searchInput.value,
            statusFilter.value,
          );
        }
      });
      paginationContainer.appendChild(prevBtn);
    }

    if (startPage > 1) {
      addPageButton(1);
      if (startPage > 2) {
        const ellipsis = document.createElement("span");
        ellipsis.className = "mx-1 text-muted";
        ellipsis.textContent = "…";
        paginationContainer.appendChild(ellipsis);
      }
    }

    for (let i = startPage; i <= endPage; i++) {
      addPageButton(i);
    }

    if (endPage < totalPages) {
      if (endPage < totalPages - 1) {
        const ellipsis = document.createElement("span");
        ellipsis.className = "mx-1 text-muted";
        ellipsis.textContent = "…";
        paginationContainer.appendChild(ellipsis);
      }
      addPageButton(totalPages);
    }

    if (page < totalPages) {
      const nextBtn = document.createElement("button");
      nextBtn.className = "btn btn-sm btn-outline-success m-1";
      nextBtn.textContent = "Next";
      nextBtn.addEventListener("click", () => {
        if (currentPage < totalPages) {
          currentPage += 1;
          loadTaskInsertions(
            currentPage,
            searchInput.value,
            statusFilter.value,
          );
        }
      });
      paginationContainer.appendChild(nextBtn);
    }
  }

  // ============================================
  // 🔎 FILTER EVENTS
  // ============================================
  searchInput.addEventListener("input", () => {
    currentPage = 1;
    loadTaskInsertions(currentPage, searchInput.value, statusFilter.value);
  });

  statusFilter.addEventListener("change", () => {
    currentPage = 1;
    loadTaskInsertions(currentPage, searchInput.value, statusFilter.value);
  });

  // 🚀 INITIAL LOAD
  loadTaskInsertions(currentPage, "", "Pending");
});

// ============================================
// 📄 VIEW TASK INSERTION REQUEST MODAL
// ============================================
function viewRequest(request_uid) {
  fetch(
    `../backend/dtr-requests/get_task_insertion_details.php?request_uid=${encodeURIComponent(
      request_uid,
    )}`,
  )
    .then((res) => res.json())
    .then((req) => {
      document.getElementById("viewTaskRequestId").innerHTML =
        `<span class="badge bg-success">${req.request_uid}</span>`;
      document.getElementById("viewRequestor").textContent =
        req.requestor_name || "N/A";
      document.getElementById("viewTaskDate").textContent =
        req.task_date || "N/A";
      document.getElementById("viewDateRequested").textContent = formatDateTime(
        req.request_created_at,
      );
      document.getElementById("viewWorkMode").textContent =
        req.work_mode || "N/A";
      document.getElementById("viewTaskDescription").textContent =
        req.task_description || "N/A";
      document.getElementById("viewStartTime").textContent =
        formatTimeHHMM(req.start_time) || "--";
      document.getElementById("viewEndTime").textContent =
        formatTimeHHMM(req.end_time) || "--";
      document.getElementById("viewTaskReason").textContent =
        req.reason || "No reason provided";
      document.getElementById("viewTaskStatus").innerHTML =
        `<span class="badge ${getStatusClass(req.status)}">${
          req.status
        }</span>`;

      const actionButtons = document.getElementById("actionButtons");
      actionButtons.innerHTML = "";

      //COMMENT OUT CODE (WORKING VERSION)
      /*
      if (
        req.status === "Pending" &&
        ["admin", "hr", "executive", "supervisor"].includes(USER_ROLE)
      ) {
        */
      if (req.status === "Pending" && req.can_approve === true) {
        const approveBtn = document.createElement("button");
        approveBtn.className = "btn btn-success rounded-pill px-4";
        approveBtn.textContent = "Approve";
        approveBtn.addEventListener("click", () =>
          updateRequestStatus(req.request_uid, "Approved"),
        );

        const rejectBtn = document.createElement("button");
        rejectBtn.className = "btn btn-danger rounded-pill px-4 ms-2";
        rejectBtn.textContent = "Reject";
        rejectBtn.addEventListener("click", () =>
          updateRequestStatus(req.request_uid, "Rejected"),
        );

        actionButtons.appendChild(approveBtn);
        actionButtons.appendChild(rejectBtn);
      } else {
        actionButtons.innerHTML = `<span class="text-muted">No actions available</span>`;
      }

      const modal = new bootstrap.Modal(
        document.getElementById("viewTaskInsertionModal"),
      );
      modal.show();
    })
    .catch((err) => console.error("Error fetching request details:", err));
}

// ============================================
// ✏️ EDIT TASK INSERTION REQUEST
// ============================================
function editRequest(request_uid) {
  // Clear any previous success or error message.
  const alertDiv = document.getElementById("editTaskInsertionAlert");

  if (alertDiv) {
    alertDiv.textContent = "";
    alertDiv.className = "alert d-none";
  }

  //console.log("Opening edit modal for request:", request_uid);

  fetch(
    `../backend/dtr-requests/get_task_insertion_details.php?request_uid=${encodeURIComponent(
      request_uid,
    )}`,
  )
    .then((res) => res.json())
    .then((req) => {
      console.log("Request details received:", req);

      // ============================================
      // CHECK EDIT PERMISSION
      // ============================================

      if (!req.can_edit) {
        alert("You do not have permission to edit this request.");
        return;
      }

      // ============================================
      // GET EDIT MODAL ELEMENTS
      // ============================================

      const modalEl = document.getElementById("editTaskInsertionModal");
      const workModeSelect = document.getElementById(
        "editTaskInsertionWorkMode",
      );
      const taskSelect = document.getElementById(
        "editTaskInsertionDescription",
      );

      if (!modalEl || !workModeSelect || !taskSelect) {
        console.error("Edit modal elements not found.");
        alert("Edit modal is not loaded. Please refresh the page.");
        return;
      }

      // ============================================
      // POPULATE BASIC INFORMATION
      // ============================================

      document.getElementById("editTaskInsertionRequestUid").value =
        req.request_uid || "";

      document.getElementById("editTaskInsertionRequestIdDisplay").textContent =
        req.request_uid || "--";

      document.getElementById("editTaskInsertionRequestorDisplay").textContent =
        req.requestor_name || "N/A";

      document.getElementById("editTaskInsertionDateDisplay").textContent =
        req.task_date || "N/A";

      document.getElementById("editTaskInsertionReason").value =
        req.reason || "";

      // ============================================
      // POPULATE TIME
      // ============================================

      document.getElementById("editTaskInsertionStartTime").value =
        req.start_time ? req.start_time.substring(0, 5) : "";

      document.getElementById("editTaskInsertionEndTime").value = req.end_time
        ? req.end_time.substring(0, 5)
        : "";

      // ============================================
      // LOAD WORK MODES
      // SAME METHOD AS WORKING INSERT MODAL
      // ============================================

      console.log("Loading work modes for edit modal...");

      workModeSelect.innerHTML =
        '<option value="">Loading Work Modes...</option>';

      return fetch("../backend/get_work_modes.php")
        .then((res) => {
          if (!res.ok) {
            throw new Error(`HTTP ${res.status}`);
          }

          return res.json();
        })
        .then((data) => {
          console.log("Edit modal work modes:", data);

          workModeSelect.innerHTML =
            '<option value="">Select Work Mode</option>';

          data.forEach((mode) => {
            const option = document.createElement("option");

            option.value = mode.id;
            option.textContent = mode.name;

            if (
              req.work_mode_id != null &&
              String(mode.id) === String(req.work_mode_id)
            ) {
              option.selected = true;
            }

            workModeSelect.appendChild(option);
          });

          console.log("Selected work mode:", workModeSelect.value);

          // ============================================
          // LOAD TASK DESCRIPTIONS
          // ============================================

          if (workModeSelect.value) {
            loadEditTaskDescriptions(
              workModeSelect.value,
              req.task_description_id,
            );
          } else {
            taskSelect.innerHTML =
              '<option value="">Select Work Mode First</option>';

            taskSelect.disabled = true;
          }

          // ============================================
          // SHOW MODAL
          // ============================================

          const modal = bootstrap.Modal.getOrCreateInstance(modalEl);

          modal.show();
        });
    })
    .catch((err) => {
      console.error("Error opening edit request:", err);
      alert("Failed to load edit request: " + err.message);
    });
}

// ============================================
// � LOAD TASK DESCRIPTIONS FOR EDIT MODAL
// ============================================
function loadEditTaskDescriptions(workModeId, selectedTaskId = null) {
  if (!workModeId) {
    const select = document.getElementById("editTaskInsertionDescription");
    select.innerHTML = '<option value="">Select Work Mode First</option>';
    select.disabled = true;
    return;
  }

  fetch(`../backend/get_task_descriptions.php?work_mode_id=${workModeId}&all=1`)
    .then((res) => res.json())
    .then((data) => {
      const select = document.getElementById("editTaskInsertionDescription");
      select.innerHTML = '<option value="">Select Task</option>';
      select.disabled = false;

      if (data.length === 0) {
        select.innerHTML = '<option value="">No tasks available</option>';
        select.disabled = true;
        return;
      }

      data.forEach((td) => {
        const option = document.createElement("option");
        option.value = td.id;
        option.textContent = td.description;
        if (selectedTaskId && td.id == selectedTaskId) {
          option.selected = true;
        }
        select.appendChild(option);
      });
    })
    .catch((err) => {
      console.error("Error loading task descriptions:", err);
      const select = document.getElementById("editTaskInsertionDescription");
      select.innerHTML = '<option value="">Error loading tasks</option>';
      select.disabled = true;
    });
}

// ============================================// 🔄 WORK MODE CHANGE EVENT FOR EDIT MODAL
// ============================================
document.addEventListener("DOMContentLoaded", function () {
  const editWorkModeSelect = document.getElementById(
    "editTaskInsertionWorkMode",
  );

  if (editWorkModeSelect) {
    editWorkModeSelect.addEventListener("change", function () {
      const workModeId = this.value;
      console.log("Work mode changed in edit modal:", workModeId);

      if (workModeId) {
        loadEditTaskDescriptions(workModeId);
      } else {
        const taskSelect = document.getElementById(
          "editTaskInsertionDescription",
        );
        taskSelect.innerHTML =
          '<option value="">Select Work Mode First</option>';
        taskSelect.disabled = true;
      }
    });
  }
});

// ============================================//
// �💾 SAVE EDITED TASK INSERTION REQUEST
// ============================================

document.addEventListener("DOMContentLoaded", function () {
  const saveBtn = document.getElementById("saveEditTaskInsertionBtn");
  const form = document.getElementById("editTaskInsertionForm");

  if (!saveBtn || !form) return;

  const originalButtonHTML = '<i class="fa-solid fa-save"></i> Save Changes';

  function showEditAlert(message, type) {
    const alertDiv = document.getElementById("editTaskInsertionAlert");

    if (!alertDiv) return;

    alertDiv.className = `alert alert-${type}`;
    alertDiv.textContent = message;
    alertDiv.classList.remove("d-none");
  }

  saveBtn.addEventListener("click", async function (event) {
    event.preventDefault();

    if (saveBtn.disabled) return;

    const formData = new FormData(form);

    if (
      !formData.get("work_mode_id") ||
      !formData.get("task_description_id") ||
      !formData.get("start_time") ||
      !formData.get("reason")?.trim()
    ) {
      showEditAlert("Please fill in all required fields.", "danger");
      return;
    }

    saveBtn.disabled = true;
    saveBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving...';

    try {
      const response = await fetch(
        "../backend/dtr-requests/update_task_insertion_request.php",
        {
          method: "POST",
          body: formData,
        },
      );

      const responseText = await response.text();
      let data;

      try {
        data = JSON.parse(responseText);
      } catch {
        console.error("Invalid JSON from update endpoint:", responseText);
        throw new Error("The server returned an invalid response.");
      }

      if (!response.ok || !data.success) {
        throw new Error(
          data.message || `Update failed (HTTP ${response.status}).`,
        );
      }

      showEditAlert(data.message || "Request updated successfully.", "success");

      // Close modal after showing success.
      setTimeout(() => {
        const modalEl = document.getElementById("editTaskInsertionModal");
        const modalInstance = bootstrap.Modal.getInstance(modalEl);

        if (modalInstance) {
          modalInstance.hide();
        }

        // Trigger the table's reload listener.
        document.dispatchEvent(new CustomEvent("reloadTaskInsertions"));

        saveBtn.disabled = false;
        saveBtn.innerHTML = originalButtonHTML;
      }, 1000);
    } catch (err) {
      console.error("Error updating task insertion request:", err);

      showEditAlert(err.message || "Unable to update the request.", "danger");

      saveBtn.disabled = false;
      saveBtn.innerHTML = originalButtonHTML;
    }
  });
});

// ============================================
// ✅ APPROVE / REJECT UPDATE HANDLER
// ============================================
function updateRequestStatus(request_uid, newStatus) {
  if (!confirm(`Are you sure you want to mark this request as ${newStatus}?`))
    return;

  const alertContainer = document.getElementById("modalAlertContainer");
  if (alertContainer) alertContainer.innerHTML = "";

  fetch("../backend/dtr-requests/update_task_insertion_status.php", {
    method: "POST",
    headers: { "Content-Type": "application/x-www-form-urlencoded" },
    body: `request_uid=${encodeURIComponent(
      request_uid,
    )}&status=${encodeURIComponent(newStatus)}`,
  })
    .then((res) => res.json())
    .then((data) => {
      const alertDiv = document.createElement("div");
      alertDiv.className = `alert alert-${
        data.success ? "success" : "danger"
      } alert-dismissible fade show mt-2`;
      alertDiv.role = "alert";
      alertDiv.innerHTML = `
        ${data.message || "Something went wrong."}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
      `;
      alertContainer?.appendChild(alertDiv);

      if (data.success) {
        // Automatically dismiss the success message after 2 seconds.
        setTimeout(() => {
          alertDiv.remove();
        }, 2000);

        // Close modal and reload the table.
        setTimeout(() => {
          const modalEl = document.getElementById("viewTaskInsertionModal");
          const modalInstance = bootstrap.Modal.getInstance(modalEl);
          modalInstance?.hide();

          document.dispatchEvent(new CustomEvent("reloadTaskInsertions"));
        }, 1000);
      }
    })
    .catch(() => {
      const alertDiv = document.createElement("div");
      alertDiv.className =
        "alert alert-danger alert-dismissible fade show mt-2";
      alertDiv.role = "alert";
      alertDiv.innerHTML = `
        Unable to connect to the server.
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
      `;
      alertContainer?.appendChild(alertDiv);
    });
}
