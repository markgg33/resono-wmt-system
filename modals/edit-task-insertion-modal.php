<!-- Edit Task Insertion Modal -->
<div class="modal fade" id="editTaskInsertionModal" tabindex="-1" aria-labelledby="editTaskInsertionModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow-lg rounded-3">
            <div class="modal-header bg-success">
                <h5 class="modal-title fw-bold" id="editTaskInsertionModalLabel">Edit Task Insertion Request</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="editTaskInsertionForm">
                    <input type="hidden" id="editTaskInsertionRequestUid" name="request_uid">
                    
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Request ID</label>
                        <p class="form-control-plaintext"><span class="badge bg-success" id="editTaskInsertionRequestIdDisplay">--</span></p>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold">Requestor</label>
                        <p class="form-control-plaintext" id="editTaskInsertionRequestorDisplay">--</p>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold">Date of Task</label>
                        <p class="form-control-plaintext" id="editTaskInsertionDateDisplay">--</p>
                    </div>

                    <div class="mb-3">
                        <label for="editTaskInsertionWorkMode" class="form-label fw-semibold">Work Mode <span class="text-danger">*</span></label>
                        <select class="form-select" id="editTaskInsertionWorkMode" name="work_mode_id" required>
                            <option value="">Select Work Mode</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="editTaskInsertionDescription" class="form-label fw-semibold">Task Description <span class="text-danger">*</span></label>
                        <select class="form-select" id="editTaskInsertionDescription" name="task_description_id" required>
                            <option value="">Select Task</option>
                        </select>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="editTaskInsertionStartTime" class="form-label fw-semibold">Start Time <span class="text-danger">*</span></label>
                            <input type="time" class="form-control" id="editTaskInsertionStartTime" name="start_time" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="editTaskInsertionEndTime" class="form-label fw-semibold">End Time</label>
                            <input type="time" class="form-control" id="editTaskInsertionEndTime" name="end_time">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="editTaskInsertionReason" class="form-label fw-semibold">Reason for Task Insertion <span class="text-danger">*</span></label>
                        <textarea class="form-control" id="editTaskInsertionReason" name="reason" rows="3" required></textarea>
                    </div>

                    <div id="editTaskInsertionAlert" class="alert d-none mt-2" role="alert"></div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" id="saveEditTaskInsertionBtn" class="btn btn-success">
                    <i class="fa-solid fa-save"></i> Save Changes
                </button>
            </div>
        </div>
    </div>
</div>
