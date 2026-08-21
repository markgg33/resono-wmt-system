// ============================================
// 📜 TASK INSERTION HISTORY (with Pagination + Search + Filter)
// ============================================
document.addEventListener("DOMContentLoaded", function () {
  const tableBody = document.getElementById("task-insertion-history-table");
  const paginationContainer = document.getElementById("history-pagination");
  const searchInput = document.getElementById("searchRequest");
  const statusFilter = document.getElementById("filterStatus");

  let currentPage = 1;
  const limit = 10;

  // ============================================
  // 🔍 LOAD DATA FUNCTION
  // ============================================
  function loadHistory(page = 1, search = "", status = "All") {
    if (tableBody) {
      tableBody.innerHTML = `
        <tr>
          <td colspan="9" class="text-center text-muted">Loading...</td>
        </tr>`;
    }

    fetch(
      `../backend/dtr-requests/get_task_insertion_history.php?page=${page}&limit=${limit}&search=${encodeURIComponent(
        search
      )}&status=${encodeURIComponent(status)}`
    )
      .then((res) => res.json())
      .then((data) => {
        if (tableBody) {
          tableBody.innerHTML = "";
        }

        if (!data.success) {
          if (tableBody) {
            tableBody.innerHTML = `<tr><td colspan="9" class="text-center text-danger">${
              data.message || "Error loading data"
            }</td></tr>`;
          }
          if (paginationContainer) {
            paginationContainer.innerHTML = "";
          }
          return;
        }

        const requests = data.requests || [];
        if (!requests.length) {
          if (tableBody) {
            tableBody.innerHTML = `<tr><td colspan="9" class="text-center text-muted">No task insertion history found.</td></tr>`;
          }
          if (paginationContainer) {
            paginationContainer.innerHTML = "";
          }
          return;
        }

        // ============================================
        // 🧾 RENDER TABLE ROWS
        // ============================================
        if (tableBody) {
          requests.forEach((req) => {
            const processedBy =
              req.processed_by_name && req.processed_by_name.trim()
                ? req.processed_by_name
                : "-";
            const processedAt = req.processed_at
              ? new Date(req.processed_at).toLocaleString()
              : "-";

            const start = req.start_time ? req.start_time.slice(0, 5) : "-";
            const end = req.end_time ? req.end_time.slice(0, 5) : "-";

            const statusClass =
              req.status === "Approved"
                ? "bg-success"
                : req.status === "Rejected"
                ? "bg-danger"
                : "bg-warning text-dark";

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
              <td><span class="badge ${statusClass}">${req.status}</span></td>
              <td>${processedBy}<br><small class="text-muted">${processedAt}</small></td>
              <td>${req.remarks || "-"}</td>
            `;
            tableBody.appendChild(tr);
          });
        }

        // ============================================
        // 📄 PAGINATION
        // ============================================
        const totalPages = data.total_pages || 1;
        renderPagination(totalPages, page);
      })
      .catch((err) => {
        console.error("Error loading task insertion history:", err);
        if (tableBody) {
          tableBody.innerHTML = `<tr><td colspan="9" class="text-center text-danger">Error loading data.</td></tr>`;
        }
        if (paginationContainer) {
          paginationContainer.innerHTML = "";
        }
      });
  }

  // ============================================
  // 📄 PAGINATION BUTTONS
  // ============================================
  function renderPagination(totalPages, currentPage) {
    if (!paginationContainer) return;

    paginationContainer.innerHTML = "";
    if (totalPages <= 1) return;

    const maxVisible = 5;
    let startPage = Math.max(1, currentPage - 2);
    let endPage = Math.min(totalPages, startPage + maxVisible - 1);

    if (endPage - startPage + 1 < maxVisible) {
      startPage = Math.max(1, endPage - maxVisible + 1);
    }

    const addPageButton = (page) => {
      const btn = document.createElement("button");
      btn.className = `btn btn-sm ${
        page === currentPage ? "btn-success" : "btn-outline-success"
      } m-1`;
      btn.textContent = page;
      btn.addEventListener("click", () => {
        loadHistory(page, searchInput?.value || "", statusFilter?.value || "All");
      });
      paginationContainer.appendChild(btn);
    };

    if (startPage > 1) {
      addPageButton(1);
      if (startPage > 2) {
        const dots = document.createElement("span");
        dots.className = "mx-1 text-muted";
        dots.textContent = "…";
        paginationContainer.appendChild(dots);
      }
    }

    for (let i = startPage; i <= endPage; i++) {
      addPageButton(i);
    }

    if (endPage < totalPages) {
      if (endPage < totalPages - 1) {
        const dots = document.createElement("span");
        dots.className = "mx-1 text-muted";
        dots.textContent = "…";
        paginationContainer.appendChild(dots);
      }
      addPageButton(totalPages);
    }
  }

  // ============================================
  // 🔄 FILTER & SEARCH EVENTS
  // ============================================
  searchInput?.addEventListener("input", (e) => {
    currentPage = 1;
    loadHistory(currentPage, e.target.value, statusFilter?.value || "All");
  });

  statusFilter?.addEventListener("change", (e) => {
    currentPage = 1;
    loadHistory(currentPage, searchInput?.value || "", e.target.value);
  });

  // ============================================
  // 🚀 INITIAL LOAD
  // ============================================
  loadHistory(currentPage);
});
