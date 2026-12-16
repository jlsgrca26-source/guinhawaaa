/* ==========================================================================
   GUINHAWA — Password recovery by email (OTP)
   ========================================================================== */

(function (window, document) {
  "use strict";

  var Store = window.GuinhawaStore;

  var emailForm = document.getElementById("emailForm");
  var otpForm = document.getElementById("otpForm");
  var staffRequestForm = document.getElementById("staffRequestForm");
  var staffCodeForm = document.getElementById("staffCodeForm");
  var passwordForm = document.getElementById("passwordForm");
  var successPanel = document.getElementById("successPanel");
  var forgotLinks = document.getElementById("forgotLinks");
  var subtitle = document.getElementById("forgotSubtitle");
  var recoveryModeRow = document.getElementById("recoveryModeRow");
  var modeEmailBtn = document.getElementById("modeEmailBtn");
  var modeStaffBtn = document.getElementById("modeStaffBtn");

  if (!Store || !emailForm || !otpForm || !passwordForm) return;

  var emailInput = document.getElementById("email");
  var otpInput = document.getElementById("otp");
  var staffIdentifierInput = document.getElementById("staffIdentifier");
  var staffCodeIdentifierInput = document.getElementById("staffCodeIdentifier");
  var staffCodeInput = document.getElementById("staffCode");
  var newPassword = document.getElementById("newPassword");
  var confirmPassword = document.getElementById("confirmPassword");

  var sendCodeButton = document.getElementById("sendCodeButton");
  var verifyButton = document.getElementById("verifyButton");
  var staffRequestButton = document.getElementById("staffRequestButton");
  var staffVerifyButton = document.getElementById("staffVerifyButton");
  var haveStaffCodeButton = document.getElementById("haveStaffCodeButton");
  var backToStaffRequestButton = document.getElementById("backToStaffRequestButton");
  var savePasswordButton = document.getElementById("savePasswordButton");
  var resendButton = document.getElementById("resendButton");
  var resendLabel = document.getElementById("resendLabel");
  var changeEmailButton = document.getElementById("changeEmailButton");
  var successMessage = document.getElementById("successMessage");

  var emailStatus = document.getElementById("emailStatus");
  var otpStatus = document.getElementById("otpStatus");
  var staffRequestStatus = document.getElementById("staffRequestStatus");
  var staffCodeStatus = document.getElementById("staffCodeStatus");
  var passwordStatus = document.getElementById("passwordStatus");

  var emailError = document.getElementById("email-error");
  var otpError = document.getElementById("otp-error");
  var staffIdentifierError = document.getElementById("staffIdentifier-error");
  var staffCodeIdentifierError = document.getElementById("staffCodeIdentifier-error");
  var staffCodeError = document.getElementById("staffCode-error");
  var newPasswordError = document.getElementById("newPassword-error");
  var confirmPasswordError = document.getElementById("confirmPassword-error");

  var state = {
    mode: "email",
    email: "",
    staffIdentifier: "",
    timer: null,
    submitting: false,
  };

  /* -------------------------------- Helpers ------------------------------- */

  function setStatus(element, message, type) {
    if (!element) return;
    element.textContent = message || "";
    element.classList.remove("is-info", "is-error");
    if (type) element.classList.add(type === "error" ? "is-error" : "is-info");
  }

  function setBusy(button, busy, busyLabel, idleLabel) {
    if (!button) return;
    var label = button.querySelector(".login-button__label");
    button.disabled = busy;
    button.classList.toggle("is-loading", busy);
    if (label) label.textContent = busy ? busyLabel : idleLabel;
  }

  function fieldOf(input) {
    return input ? input.closest(".field") : null;
  }

  function clearFieldError(input, errorElement) {
    var field = fieldOf(input);
    if (field) field.classList.remove("is-invalid");
    if (errorElement) errorElement.textContent = "";
  }

  function fieldError(input, errorElement, message) {
    var field = fieldOf(input);
    if (field) field.classList.add("is-invalid");
    if (errorElement) errorElement.textContent = message;
    if (input) input.focus();
  }

  function syncModeButtons() {
    var isEmail = state.mode === "email";
    if (modeEmailBtn) {
      modeEmailBtn.setAttribute("aria-pressed", String(isEmail));
      modeEmailBtn.style.fontWeight = isEmail ? "700" : "";
      modeEmailBtn.style.textDecoration = isEmail ? "underline" : "none";
    }
    if (modeStaffBtn) {
      modeStaffBtn.setAttribute("aria-pressed", String(!isEmail));
      modeStaffBtn.style.fontWeight = !isEmail ? "700" : "";
      modeStaffBtn.style.textDecoration = !isEmail ? "underline" : "none";
    }
  }

  function showStep(step) {
    emailForm.classList.toggle("is-hidden", step !== "email");
    otpForm.classList.toggle("is-hidden", step !== "otp");
    if (staffRequestForm) staffRequestForm.classList.toggle("is-hidden", step !== "staff-request");
    if (staffCodeForm) staffCodeForm.classList.toggle("is-hidden", step !== "staff-code");
    passwordForm.classList.toggle("is-hidden", step !== "password");
    successPanel.classList.toggle("is-hidden", step !== "success");
    if (forgotLinks) forgotLinks.classList.toggle("is-hidden", step === "success");
    if (recoveryModeRow) {
      recoveryModeRow.classList.toggle("is-hidden", step === "password" || step === "success");
    }
    syncModeButtons();

    if (step === "email") {
      subtitle.textContent = "We'll send a reset code to your email.";
      emailInput.focus();
    } else if (step === "otp") {
      subtitle.textContent = "Enter the 6-digit code sent to your email.";
      otpInput.focus();
    } else if (step === "staff-request") {
      subtitle.textContent = "Ask your Administrator for a one-time reset code (no email needed).";
      if (staffIdentifierInput) staffIdentifierInput.focus();
    } else if (step === "staff-code") {
      subtitle.textContent = "Enter the 8-character code given by your Administrator.";
      if (staffCodeIdentifierInput && !staffCodeIdentifierInput.value) {
        staffCodeIdentifierInput.focus();
      } else if (staffCodeInput) {
        staffCodeInput.focus();
      }
    } else if (step === "password") {
      subtitle.textContent = "Choose a new password.";
      newPassword.focus();
    }
  }

  function stopCooldown() {
    if (state.timer) {
      window.clearInterval(state.timer);
      state.timer = null;
    }
  }

  function startCooldown(seconds) {
    stopCooldown();
    var remaining = Math.max(1, Number(seconds) || 60);
    resendButton.disabled = true;
    resendLabel.textContent = "Resend code in " + remaining + "s";

    state.timer = window.setInterval(function () {
      remaining -= 1;
      if (remaining <= 0) {
        stopCooldown();
        resendButton.disabled = false;
        resendLabel.textContent = "Resend code";
        return;
      }
      resendLabel.textContent = "Resend code in " + remaining + "s";
    }, 1000);
  }

  function wirePasswordToggle(buttonId, input) {
    var button = document.getElementById(buttonId);
    if (!button || !input) return;

    button.addEventListener("click", function () {
      var visible = input.type === "text";
      input.type = visible ? "password" : "text";
      button.classList.toggle("is-visible", !visible);
      button.setAttribute("aria-pressed", String(!visible));
      button.setAttribute("aria-label", visible ? "Show password" : "Hide password");
      input.focus();
    });
  }

  /* ------------------------------ Step 1: email --------------------------- */

  function requestCode(event, isResend) {
    if (event) event.preventDefault();
    if (state.submitting) return;

    var email = isResend ? state.email : emailInput.value.trim().toLowerCase();

    if (!email) {
      fieldError(emailInput, emailError, "Enter your email.");
      return;
    }

    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      fieldError(emailInput, emailError, "Enter a valid email.");
      return;
    }

    clearFieldError(emailInput, emailError);
    state.email = email;
    state.submitting = true;

    if (isResend) {
      resendButton.disabled = true;
      setStatus(otpStatus, "Sending a new code\u2026", "info");
    } else {
      setBusy(sendCodeButton, true, "Sending", "Send code");
      setStatus(emailStatus, "Sending your code\u2026", "info");
    }

    Store.forgotPassword(email).then(function (result) {
      state.submitting = false;
      if (isResend) {
        if (!result.ok) {
          setStatus(otpStatus, result.message, "error");
          startCooldown(result.retryAfter || 10);
          return;
        }
        setStatus(otpStatus, (result.body && result.body.message) || "If an eligible account is associated with this email address, you will receive a recovery code shortly.", "info");
        otpInput.value = "";
        startCooldown(60);
        otpInput.focus();
        return;
      }

      setBusy(sendCodeButton, false, "Sending", "Send code");

      if (!result.ok) {
        setStatus(emailStatus, result.message, "error");
        return;
      }

      otpInput.value = "";
      clearFieldError(otpInput, otpError);
      setStatus(
        otpStatus,
        (result.body && result.body.message) || "If an eligible account is associated with this email address, you will receive a recovery code shortly.",
        "info"
      );
      setStatus(emailStatus, "", "");
      showStep("otp");
      startCooldown(60);
    }, function () {
      state.submitting = false;
      setBusy(sendCodeButton, false, "Sending", "Send code");
      if (isResend) {
        resendButton.disabled = false;
        setStatus(otpStatus, "Could not reach the server. Please try again.", "error");
      } else {
        setStatus(emailStatus, "Could not reach the server. Please try again.", "error");
      }
    });
  }

  emailForm.addEventListener("submit", function (event) {
    requestCode(event, false);
  });

  emailInput.addEventListener("input", function () {
    clearFieldError(emailInput, emailError);
    setStatus(emailStatus, "", "");
  });

  resendButton.addEventListener("click", function () {
    if (resendButton.disabled) return;
    requestCode(null, true);
  });

  changeEmailButton.addEventListener("click", function () {
    stopCooldown();
    resendButton.disabled = true;
    resendLabel.textContent = "Resend code in 60s";
    otpInput.value = "";
    setStatus(otpStatus, "", "");
    setStatus(emailStatus, "", "");
    showStep("email");
  });

  /* ------------------------------ Step 2: OTP ----------------------------- */

  otpInput.addEventListener("input", function () {
    var digits = otpInput.value.replace(/\D+/g, "").slice(0, 6);
    if (digits !== otpInput.value) otpInput.value = digits;
    clearFieldError(otpInput, otpError);
    setStatus(otpStatus, "", "");
  });

  otpForm.addEventListener("submit", function (event) {
    event.preventDefault();
    if (state.submitting) return;

    var code = otpInput.value.replace(/\D+/g, "");
    if (code.length !== 6) {
      fieldError(otpInput, otpError, "Enter the 6-digit code.");
      return;
    }

    clearFieldError(otpInput, otpError);
    state.submitting = true;
    setBusy(verifyButton, true, "Verifying", "Verify code");
    setStatus(otpStatus, "Checking your code\u2026", "info");

    Store.verifyPasswordOtp(code).then(function (result) {
      state.submitting = false;
      setBusy(verifyButton, false, "Verifying", "Verify code");

      if (!result.ok) {
        setStatus(otpStatus, result.message, "error");
        return;
      }

      stopCooldown();
      setStatus(otpStatus, "", "");
      showStep("password");
    }, function () {
      state.submitting = false;
      setBusy(verifyButton, false, "Verifying", "Verify code");
      setStatus(otpStatus, "Could not reach the server. Please try again.", "error");
    });
  });

  /* --------------------- Staff reset code (no email) ---------------------- */

  if (modeEmailBtn) {
    modeEmailBtn.addEventListener("click", function () {
      state.mode = "email";
      stopCooldown();
      showStep("email");
    });
  }

  if (modeStaffBtn) {
    modeStaffBtn.addEventListener("click", function () {
      state.mode = "staff";
      stopCooldown();
      showStep("staff-request");
    });
  }

  if (staffIdentifierInput) {
    staffIdentifierInput.addEventListener("input", function () {
      clearFieldError(staffIdentifierInput, staffIdentifierError);
      setStatus(staffRequestStatus, "", "");
    });
  }

  if (staffCodeIdentifierInput) {
    staffCodeIdentifierInput.addEventListener("input", function () {
      clearFieldError(staffCodeIdentifierInput, staffCodeIdentifierError);
      setStatus(staffCodeStatus, "", "");
    });
  }

  if (staffCodeInput) {
    staffCodeInput.addEventListener("input", function () {
      var raw = staffCodeInput.value.toUpperCase().replace(/[^A-Z0-9]+/g, "").slice(0, 8);
      var formatted = raw.length > 4 ? raw.slice(0, 4) + "-" + raw.slice(4) : raw;
      if (formatted !== staffCodeInput.value) staffCodeInput.value = formatted;
      clearFieldError(staffCodeInput, staffCodeError);
      setStatus(staffCodeStatus, "", "");
    });
  }

  if (staffRequestForm) {
    staffRequestForm.addEventListener("submit", function (event) {
      event.preventDefault();
      var identifier = staffIdentifierInput ? staffIdentifierInput.value.trim() : "";
      if (!identifier) {
        fieldError(staffIdentifierInput, staffIdentifierError, "Enter your username, Staff ID, or verified email.");
        return;
      }
      clearFieldError(staffIdentifierInput, staffIdentifierError);
      state.staffIdentifier = identifier;
      setBusy(staffRequestButton, true, "Sending request", "Request reset code");
      setStatus(staffRequestStatus, "Sending request to Administrator\u2026", "info");

      Store.staffForgotPassword(identifier).then(function (result) {
        setBusy(staffRequestButton, false, "Sending request", "Request reset code");
        if (!result.ok) {
          setStatus(staffRequestStatus, result.message, "error");
          return;
        }
        if (staffCodeIdentifierInput) staffCodeIdentifierInput.value = identifier;
        if (staffCodeInput) staffCodeInput.value = "";
        setStatus(
          staffCodeStatus,
          (result.body && result.body.message) || "Ask your Administrator for your one-time code, then enter it below.",
          "info"
        );
        setStatus(staffRequestStatus, "", "");
        showStep("staff-code");
      });
    });
  }

  if (haveStaffCodeButton) {
    haveStaffCodeButton.addEventListener("click", function () {
      var idVal = staffIdentifierInput ? staffIdentifierInput.value.trim() : "";
      if (staffCodeIdentifierInput && idVal) staffCodeIdentifierInput.value = idVal;
      setStatus(staffCodeStatus, "", "");
      showStep("staff-code");
    });
  }

  if (backToStaffRequestButton) {
    backToStaffRequestButton.addEventListener("click", function () {
      setStatus(staffCodeStatus, "", "");
      showStep("staff-request");
    });
  }

  if (staffCodeForm) {
    staffCodeForm.addEventListener("submit", function (event) {
      event.preventDefault();
      var identifier = staffCodeIdentifierInput ? staffCodeIdentifierInput.value.trim() : "";
      var code = staffCodeInput ? staffCodeInput.value.toUpperCase().replace(/[^A-Z0-9]+/g, "") : "";
      if (!identifier) {
        fieldError(staffCodeIdentifierInput, staffCodeIdentifierError, "Enter your username, Staff ID, or email.");
        return;
      }
      if (code.length !== 8) {
        fieldError(staffCodeInput, staffCodeError, "Enter the 8-character code from your Administrator.");
        return;
      }

      clearFieldError(staffCodeIdentifierInput, staffCodeIdentifierError);
      clearFieldError(staffCodeInput, staffCodeError);
      setBusy(staffVerifyButton, true, "Verifying", "Verify code");
      setStatus(staffCodeStatus, "Checking your code\u2026", "info");

      Store.staffVerifyResetCode(identifier, code).then(function (result) {
        setBusy(staffVerifyButton, false, "Verifying", "Verify code");
        if (!result.ok) {
          setStatus(staffCodeStatus, result.message, "error");
          return;
        }
        state.mode = "staff";
        setStatus(staffCodeStatus, "", "");
        showStep("password");
      });
    });
  }

  /* --------------------------- Step 3: new password ----------------------- */

  wirePasswordToggle("toggleNewPassword", newPassword);
  wirePasswordToggle("toggleConfirmPassword", confirmPassword);

  function passwordProblem(value) {
    if (value.length < 10) return "Use at least 10 characters.";
    if (value.length > 128) return "Use 128 characters or fewer.";
    if (!/[a-z]/.test(value)) return "Include at least one lowercase letter.";
    if (!/[A-Z]/.test(value)) return "Include at least one uppercase letter.";
    if (!/[0-9]/.test(value)) return "Include at least one number.";
    return "";
  }

  newPassword.addEventListener("input", function () {
    clearFieldError(newPassword, newPasswordError);
    setStatus(passwordStatus, "", "");
  });

  confirmPassword.addEventListener("input", function () {
    clearFieldError(confirmPassword, confirmPasswordError);
    setStatus(passwordStatus, "", "");
  });

  passwordForm.addEventListener("submit", function (event) {
    event.preventDefault();
    if (state.submitting) return;

    var value = newPassword.value;
    var confirm = confirmPassword.value;

    var problem = passwordProblem(value);
    if (problem) {
      fieldError(newPassword, newPasswordError, problem);
      return;
    }

    if (value !== confirm) {
      fieldError(confirmPassword, confirmPasswordError, "The two passwords do not match.");
      return;
    }

    clearFieldError(newPassword, newPasswordError);
    clearFieldError(confirmPassword, confirmPasswordError);
    state.submitting = true;
    setBusy(savePasswordButton, true, "Saving", "Save password");
    setStatus(passwordStatus, "Saving\u2026", "info");

    var submitReset = state.mode === "staff"
      ? Store.staffResetPassword(value, confirm)
      : Store.completePasswordReset(value, confirm);

    submitReset.then(function (result) {
      state.submitting = false;
      setBusy(savePasswordButton, false, "Saving", "Save password");

      if (!result.ok) {
        setStatus(passwordStatus, result.message, "error");
        return;
      }

      if (successMessage) {
        successMessage.textContent = "You can sign in now.";
      }
      passwordForm.reset();
      showStep("success");
    }, function () {
      state.submitting = false;
      setBusy(savePasswordButton, false, "Saving", "Save password");
      setStatus(passwordStatus, "Could not reach the server. Please try again.", "error");
    });
  });

  /* --------------------------------- Init --------------------------------- */

  showStep("email");
})(window, document);
