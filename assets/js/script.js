// ===== DEBUG TOGGLE =====
const SM_DEBUG = true;
function smLog(...args) { if (SM_DEBUG && window.console) console.log('[SM]', ...args); }
function smWarn(...args) { if (SM_DEBUG && window.console) console.warn('[SM]', ...args); }

// === Token capture: run ASAP (before DOMContentLoaded) =========================
; (function captureTokenAndSetSession() {
  try {
    const url = new URL(window.location.href);
    const token = url.searchParams.get('token');

    smLog('Service page load', { href: url.href, hasTokenParam: !!token });

    if (!token) return;

    // 1) Try cookie
    const cookieParts = [
      `sm_jwt=${encodeURIComponent(token)}`,
      'path=/',
      'samesite=lax'
    ];
    if (location.protocol === 'https:') cookieParts.push('secure');
    document.cookie = cookieParts.join('; ');

    const cookieSet = /(?:^|; )sm_jwt=/.test(document.cookie);

    // 2) Fallback to localStorage if cookie failed (dev envs or odd policies)
    if (!cookieSet) {
      try {
        localStorage.setItem('sm_jwt_fallback', token);
        smWarn('Cookie write failed; using localStorage fallback');
      } catch (e) {
        smWarn('Both cookie and localStorage write failed', e);
      }
    }

    // 3) Clean the URL (remove token, preserve others)
    url.searchParams.delete('token');
    const clean = url.pathname + (url.search ? url.search : '') + url.hash;
    history.replaceState(null, '', clean);

    smLog('Token captured', { tokenLen: token.length, cookieSet, cleanUrl: clean });
  } catch (e) {
    smWarn('Token capture failed', e);
  }
})();

// === Small helpers =============================================================
function getJWT() {
  // Prefer cookie
  const m = document.cookie.match(/(?:^|; )sm_jwt=([^;]+)/);
  if (m) return decodeURIComponent(m[1]);

  // Fallback (if cookie blocked or not written)
  try {
    const t = localStorage.getItem('sm_jwt_fallback');
    return t || null;
  } catch { return null; }
}

async function postAjax(action, data) {
  const res = await fetch(HaiSurvey.ajaxUrl + '?action=' + encodeURIComponent(action), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    credentials: 'same-origin',
    body: JSON.stringify(data || {})
  });
  const json = await res.json().catch(() => ({}));
  if (!res.ok || json.success === false) throw new Error(json?.data?.message || json?.message || 'Request failed');
  return json.data || json;
}


function parseJwtPayload(token) {
  try {
    const base64Url = token.split('.')[1];
    if (!base64Url) return null;
    const base64 = base64Url.replace(/-/g, '+').replace(/_/g, '/');
    const padded = base64 + '='.repeat((4 - (base64.length % 4)) % 4);
    const json = atob(padded);
    const jsonStr = decodeURIComponent(Array.prototype.map.call(json, c =>
      '%' + ('00' + c.charCodeAt(0).toString(16)).slice(-2)
    ).join(''));
    return JSON.parse(jsonStr);
  } catch { return null; }
}

function getEmailFromJWT() {
  const jwt = getJWT();
  if (!jwt) return '';
  const p = parseJwtPayload(jwt);
  if (!p) return '';
  let email = p.email || p.mail || p.e || (p.user && p.user.email) || p.preferred_username || '';
  if (!email && typeof p.sub === 'string' && p.sub.includes('@')) email = p.sub;
  return (email || '').toString().trim().toLowerCase();
}

// === Force-intro / blocked-email cookie helpers (unchanged, with logs) =========
; (function setupIntroFlags() {
  window.HAI = window.HAI || {};
  function getCookie(name) {
    const m = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[-[\]{}()*+?.,\\^$|#\\s]/g, '\\$&') + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : null;
  }
  function clearCookie(name) {
    document.cookie = name + '=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT' +
      (location.protocol === 'https:' ? '; secure' : '') + '; samesite=lax';
  }
  window.HAI.getBlockedEmail = () => {
    const v = getCookie('hai_block_email');
    return v ? decodeURIComponent(v) : null;
  };
  window.HAI.clearBlockFlags = () => {
    clearCookie('hai_force_intro');
    clearCookie('hai_block_email');
  };
  window.addEventListener('pageshow', function () {
    const force = getCookie('hai_force_intro');
    const hasJWT = /(?:^|; )sm_jwt=/.test(document.cookie) || !!getJWT();
    if (force && !hasJWT && window.__haiSurvey) {
      try { window.__haiSurvey.currentPageNo = 0; smLog('pageshow: forced intro (no JWT)'); } catch (e) { }
    }
    if (force) clearCookie('hai_force_intro');
  });
})();

// === MAIN (DOM ready) ==========================================================
document.addEventListener("DOMContentLoaded", function () {
  smLog('DOMContentLoaded', {
    hasJWT: !!getJWT(),
    cookiePreview: document.cookie.split('; ').filter(c => c.startsWith('sm_jwt=')).join('; ')
  });

  const container = document.getElementById("holistic-experience");
  const surveyContainer = document.getElementById("surveyContainer");
  const spinner = document.getElementById("spinner");
  if (!container) { smWarn('Missing #holistic-experience'); return; }

  const surveyUrl = container.getAttribute("data-survey-url");
  const module = container.getAttribute("data-module") || "palm-reading";

  function generateUUID() {
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
      const r = Math.random() * 16 | 0, v = c === 'x' ? r : (r & 0x3 | 0x8);
      return v.toString(16);
    });
  }
  const uuid = sessionStorage.getItem("holistic_user_uuid") || generateUUID();
  sessionStorage.setItem("holistic_user_uuid", uuid);

  spinner.style.display = "block";

  fetch(surveyUrl)
    .then((response) => {
      if (!response.ok) throw new Error("Survey JSON not found");
      return response.json();
    })
    .then((surveyJSON) => {
      Survey.StylesManager.applyTheme("sharp");
      Survey.Serializer.addProperty("questionbase", { name: "acceptCamera:boolean", default: false });
      Survey.Serializer.addProperty("file", { name: "showCameraOption:boolean", default: true });

      const survey = new Survey.Model(surveyJSON);
      window.__haiSurvey = survey; // for pageshow guard

      // Prefill email from JWT (best-effort)
      try {
        const jwtEmailPrefill = getEmailFromJWT();
        if (jwtEmailPrefill) {
          const current = survey.getValue('email');
          if (!current || !String(current).trim()) {
            survey.setValue('email', jwtEmailPrefill);
            smLog('Prefilled email from JWT', jwtEmailPrefill);
          }
        }
      } catch { }

      // SKIP INTRO if we have JWT
      const hasJwt = !!getJWT();
      smLog('Survey init', { hasJwt, currentPageBefore: survey.currentPageNo });
      if (hasJwt) {
        try {
          const verifyPage = survey.getPageByName('verifyEmail');
          const afterVerifyIndex = verifyPage ? (survey.pages.indexOf(verifyPage) + 1) : 1;
          survey.currentPageNo = Math.max(afterVerifyIndex, survey.currentPageNo);
          smLog('Intro+Verify skipped due to JWT', { currentPageAfter: survey.currentPageNo });
        } catch (e) { smWarn('Cannot set currentPageNo', e); }
      }

      // —— existing page change hook (unchanged, with logs) ——
      survey.onCurrentPageChanged.add(async (sender, options) => {
        if (options.oldCurrentPage && options.oldCurrentPage.name === "intro") {
          const data = sender.data;

          // only trigger OTP if NOT logged in
          if (getJWT()) return;

          // minimal payload for OTP start
          const otpPayload = {
            uuid,
            name: data.name || '',
            email: (data.email || '').trim().toLowerCase(),
            gender: data.gender || '',
            dob: data.dob || ''   // include dob if your intro page collects it
          };

          // guard (simple)
          if (!otpPayload.name || !otpPayload.email) {
            smWarn('Name and email are required to start OTP');
            const intro = sender.getPageByName('intro');
            if (intro) sender.currentPage = intro;
            return;
          }

          const mailerSpinner = document.createElement("div");
          mailerSpinner.id = "mailerSyncSpinner";
          mailerSpinner.innerHTML = "📧 Sending you a verification code…";
          mailerSpinner.style.cssText = "font-size:0.9em;color:#555;margin-top:10px;text-align:center;";
          const surveyFooter = document.querySelector(".sv-footer") || document.querySelector(".sv-root");
          if (surveyFooter) surveyFooter.appendChild(mailerSpinner);

          try {
            // START OTP
            const res = await postAjax('hai_otp_start', otpPayload);
            smLog('OTP start', res);

            // Save email for verify/resend calls (no need to use sessionStorage)
            window.__haiPendingEmail = otpPayload.email;

            if (res.status === 'verify_email') {
              const verifyPage = sender.getPageByName('verifyEmail');
              if (verifyPage) sender.currentPage = verifyPage;
              return; // stop here, user must verify
            }

            if (res.status === 'show_packages' && res.redirect_url) {
              const intro = sender.getPageByName('intro');
              if (intro) sender.currentPage = intro;
              if (typeof window.showOfferingsModal === 'function') {
                window.showOfferingsModal(res.redirect_url);
              } else {
                window.location.href = res.redirect_url;
              }
              return;
            }

            // fallback
            smWarn('Unexpected OTP start response', res);
          } catch (err) {
            smWarn('OTP start failed', err);
            const intro = sender.getPageByName('intro');
            if (intro) sender.currentPage = intro;
            alert('Could not send verification email. Please try again.');
          } finally {
            mailerSpinner.remove();
          }
        }
      });


      // —— custom palm capture hookup (unchanged) ——
      survey.onAfterRenderQuestion.add((s, options) => {
        if (options.question.name === "customPalmCapture") initializePalmCaptureUI(survey);
      });

      survey.onServerValidateQuestions.add(async function (sender, options) {
        const pageName = sender.currentPage ? sender.currentPage.name : '';

        if (pageName === 'verifyEmail') {
          const code = (sender.getValue('otpCode') || '').toString().trim();
          if (code.length !== 6) {
            options.errors = [{ name: 'otpCode', text: 'Enter the 6-digit code we emailed you.' }];
            options.complete();
            return;
          }

          try {
            // 1) VERIFY OTP
            const verify = await postAjax('hai_otp_verify', {
              email: window.__haiPendingEmail,
              code
            });
            smLog('OTP verify', verify);

            if (verify.status !== 'verified' || !verify.payload) {
              throw new Error('Invalid verification response.');
            }

            // 2) NOW create/sync in MailerLite via your existing endpoint
            const payload = {
              // HAI_Questionnaire_Handler->handle_subscriber expects at least name,email,uuid
              name: verify.payload.name || '',
              email: verify.payload.email || window.__haiPendingEmail || '',
              uuid: verify.payload.uuid || '',
              gender: verify.payload.gender || '',
              dob: verify.payload.dob || ''
            };

            const sub = await postAjax('hai_handle_subscriber', payload);
            smLog('Subscriber result', sub);

            if (sub.status === 'proceed') {
              sender.setValue('emailVerified', true);
              const okEl = document.getElementById('otpOk'); if (okEl) okEl.style.display = 'block';
              options.complete(); // let SurveyJS go to the next page
              return;
            }

            if (sub.status === 'login' && sub.redirect_url) {
              window.location.href = sub.redirect_url;
              return;
            }

            if (sub.status === 'show_packages' && sub.redirect_url) {
              if (typeof window.showOfferingsModal === 'function') {
                window.showOfferingsModal(sub.redirect_url);
              } else {
                window.location.href = sub.redirect_url;
              }
              return;
            }

            // fallback
            throw new Error('Unexpected subscriber response.');
          } catch (e) {
            const msg = e.message || 'Verification failed. Please try again.';
            const errEl = document.getElementById('otpError');
            if (errEl) { errEl.textContent = msg; errEl.style.display = 'block'; }
            options.errors = [{ name: 'otpCode', text: msg }];
            options.complete(); // stay on verify page
          }
          return; // don't fall through
        }

        // all other pages
        options.complete();
      });


      // --- OTP verify page wiring ---
      survey.onAfterRenderPage.add(function (sender, options) {
        if (options.page.name !== 'verifyEmail') return;

        const btn = document.getElementById('otpResend');
        const errEl = document.getElementById('otpError');
        const okEl = document.getElementById('otpOk');
        const timerEl = document.getElementById('otpTimer');

        function setErr(msg) { if (errEl) { errEl.textContent = msg || ''; errEl.style.display = msg ? 'block' : 'none'; } if (okEl) okEl.style.display = 'none'; }

        async function startResendCooldown(sec = 30) {
          if (!timerEl) return;
          btn && (btn.disabled = true);
          let t = sec;
          timerEl.textContent = `(you can resend in ${t}s)`;
          const id = setInterval(() => {
            t -= 1;
            if (t <= 0) { clearInterval(id); timerEl.textContent = ''; btn && (btn.disabled = false); }
            else { timerEl.textContent = `(you can resend in ${t}s)`; }
          }, 1000);
        }

        if (btn && !btn.dataset.bound) {
          btn.dataset.bound = '1';
          btn.addEventListener('click', async function () {
            try {
              btn.disabled = true; setErr('');
              // You can send just the email; backend has stored the rest with the OTP row
              await postAjax('hai_otp_start', { email: window.__haiPendingEmail });
              startResendCooldown(30);
            } catch (e) {
              setErr(e.message || 'Could not resend. Try again.');
              btn.disabled = false;
            }
          });
          // initial cooldown right after first email was sent
          startResendCooldown(30);
        }

        // Soft clear error when editing the code
        const codeInput = document.querySelector('input[name="otpCode"]');
        if (codeInput && !codeInput.dataset.bound) {
          codeInput.dataset.bound = '1';
          codeInput.addEventListener('input', () => setErr(''));
        }
      });



      // —— completion flow (unchanged, with a couple logs) ——
      survey.showCompletedPage = false;

      survey.onComplete.add(async (sender) => {
        const data = sender.data; const jwt = getJWT();
        const topic = jwt ? 'general' : 'intro';

        let emailForPayload = (data.email || '').trim().toLowerCase();
        if (!emailForPayload) { try { emailForPayload = getEmailFromJWT() || ''; } catch { } }

        const payload = {
          uuid,
          name: data.name || '',
          email: emailForPayload,
          gender: data.gender || '',
          module, topic,
          answers: {
            vibe_today: data.vibe_today,
            intuition_level: data.intuition_level,
            spiritual_style: data.spiritual_style,
            life_theme: data.life_theme,
            free_text: data.free_text
          },
          palm_image: data.palm_image || ''
        };
        spinner.style.display = 'block'; surveyContainer.style.display = 'none';
        smLog('Submitting report', { topic, hasJWT: !!jwt });

        try {
          const res = await fetch('/wp-admin/admin-ajax.php?action=hai_generate_report', {
            method: 'POST', credentials: 'include',
            headers: Object.assign({ 'Content-Type': 'application/json' }, jwt ? { 'Authorization': 'Bearer ' + jwt } : {}),
            body: JSON.stringify(payload)
          });
          if (!res.ok) { const text = await res.text(); throw new Error(`HTTP ${res.status}: ${text}`); }
          const json = await res.json(); spinner.style.display = 'none';

          if (json.success && json.data?.redirect) return window.location.href = json.data.redirect;
          if (json.success && json.data?.error) { alert(json.data.error); return window.location.href = json.data.purchase_url; }
          if (json.success && json.data?.html) {
            surveyContainer.innerHTML = `
              <div class="thank-you-message">
                <h3>🧘‍♀️ Thank you for sharing</h3>
                <div class="openai-result">${json.data.html}</div>
              </div>`;
            surveyContainer.style.display = 'block'; return;
          }
          smWarn('Unexpected response', json);
          alert('Something went wrong with your report. Please try again.');
        } catch (err) {
          spinner.style.display = 'none'; smWarn('Fetch error', err);
          alert('Oops, something went wrong. Please refresh and try again.');
        }
      });

      spinner.style.display = "none";
      surveyContainer.style.display = "block";
      survey.render(surveyContainer);

      smLog('Survey rendered', { currentPage: window.__haiSurvey?.currentPageNo, hasJWT: !!getJWT() });
    })
    .catch((error) => {
      spinner.innerHTML = `<p style="color: red;">Failed to load survey: ${error.message}</p>`;
      smWarn("Survey load error", error);
    });

  // —— capture UI initializer (unchanged; included for completeness) ——
  function initializePalmCaptureUI(survey) {
    const uploadBtn = document.getElementById("uploadBtn");
    const fileInput = document.getElementById("fileInput");
    const cameraBtn = document.getElementById("cameraBtn");
    const changeBtn = document.getElementById("changeBtn");
    const video = document.getElementById("video");
    const snapBtn = document.getElementById("snapBtn");
    const preview = document.getElementById("preview");
    const instructionBlock = document.getElementById("palmInstructions");

    const showChangeOption = () => { if (changeBtn) changeBtn.style.display = "inline-block"; };
    const hideInstructions = () => { if (instructionBlock) instructionBlock.style.display = "none"; };

    if (uploadBtn) uploadBtn.onclick = () => { hideInstructions(); fileInput.click(); };

    if (fileInput) {
      fileInput.onchange = () => {
        const file = fileInput.files[0];
        if (file && file.type.startsWith("image/")) {
          const reader = new FileReader();
          reader.onload = function (e) {
            const img = new Image();
            img.onload = () => {
              const canvas = document.createElement("canvas");
              const ctx = canvas.getContext("2d");
              const maxWidth = 600, maxHeight = 800;
              const ratio = Math.min(maxWidth / img.width, maxHeight / img.height);
              const width = img.width * ratio, height = img.height * ratio;
              canvas.width = width; canvas.height = height;
              ctx.drawImage(img, 0, 0, width, height);
              const resizedBase64 = canvas.toDataURL("image/jpeg", 0.85);
              preview.src = resizedBase64; preview.style.display = "block";
              survey.setValue("palm_image", resizedBase64);
              showChangeOption();
            };
            img.src = e.target.result;
          };
          reader.readAsDataURL(file);
        }
      };
    }

    if (cameraBtn) {
      cameraBtn.onclick = async () => {
        hideInstructions(); preview.style.display = "none";
        snapBtn.style.display = "inline-block"; video.style.display = "block";
        try {
          const stream = await navigator.mediaDevices.getUserMedia({ video: true });
          video.srcObject = stream;
          snapBtn.onclick = () => {
            const canvas = document.createElement("canvas");
            const ctx = canvas.getContext("2d");
            canvas.width = video.videoWidth; canvas.height = video.videoHeight;
            ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
            const jpegBase64 = canvas.toDataURL("image/jpeg", 0.85);
            preview.src = jpegBase64; preview.style.display = "block";
            survey.setValue("palm_image", jpegBase64);
            showChangeOption();
            stream.getTracks().forEach((t) => t.stop());
            video.style.display = "none"; snapBtn.style.display = "none";
          };
        } catch (err) { alert("Camera access denied or not supported."); console.error(err); }
      };
    }

    if (changeBtn) {
      changeBtn.onclick = () => {
        preview.src = ""; preview.style.display = "none";
        survey.setValue("palm_image", null);
        fileInput.value = ""; video.style.display = "none";
        snapBtn.style.display = "none"; changeBtn.style.display = "none";
      };
    }
  }

});

// — Delegated listener for follow-up report buttons (unchanged) —
document.body.addEventListener('click', function (e) {
  if (!e.target.classList.contains('btn-report')) return;
  const btn = e.target;

  if (!ensureAuth(window.location.pathname + window.location.search)) {
    e.preventDefault();
    return;
  }

  const container = btn.closest('.report-buttons');
  const topicMap = { 'btn-topic-love': 'love', 'btn-topic-wealth': 'wealth', 'btn-topic-energy': 'energy' };
  let topic = Object.keys(topicMap).find(cls => btn.classList.contains(cls));
  if (!topic) return;
  const contextId = container.getAttribute('data-context-id') || '';

  btn.disabled = true; const original = btn.innerText; btn.innerText = '⏳ Summoning insight…';

  fetch('/wp-admin/admin-ajax.php?action=hai_generate_followup', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      ...(getJWT() ? { 'Authorization': 'Bearer ' + getJWT() } : {})
    },
    body: JSON.stringify({ topic: topicMap[topic], context_id: contextId })
  })
    .then(r => r.json())
    .then(json => {
      if (json.success && json.data.html) {
        const followUp = document.createElement('div');
        followUp.className = 'follow-up-result'; followUp.innerHTML = json.data.html;
        container.after(followUp);
      } else { alert('Could not fetch more insight. Try again later.'); }
    })
    .catch(() => alert('Network error – please try again.'))
    .finally(() => { btn.disabled = false; btn.innerText = original; });
});

// ——— Auth redirect helper (only change: preserve query) ———
function ensureAuth(statePath) {
  const jwt = getJWT();
  if (jwt) { smLog('ensureAuth: already authenticated'); return true; }

  // Keep full current URL (path + query) for return
  const redirectUri = window.location.origin + window.location.pathname + window.location.search;
  const state = statePath || (window.location.pathname + window.location.search);

  const loginUrl =
    'https://soul-mirror.local/login'
    + '?redirect_uri=' + encodeURIComponent(redirectUri)
    + '&state=' + encodeURIComponent(state);

  smLog('ensureAuth: redirecting to Account login', { loginUrl, redirectUri, state });
  window.location.href = loginUrl;
  return false;
}
