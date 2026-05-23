/**
 * Sport Predictor — Frontend JavaScript
 * نسخه بهبودیافته با Fetch API و پشتیبانی فارسی
 */

(function () {
    'use strict';

    // ============================================================
    // ثابت‌ها و تنظیمات
    // ============================================================
    var MAX_SCORE = 99;
    var SUCCESS_MSG_TIMEOUT = 4000; // محو پیام موفقیت بعد از ۴ ثانیه
    var ERROR_MSG_TIMEOUT = 6000;   // محو پیام خطا بعد از ۶ ثانیه

    // ============================================================
    // ابزار: تبدیل اعداد فارسی/عربی به انگلیسی
    // ============================================================
    function normalizeDigits(str) {
        if (typeof str !== 'string') return str;
        var persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        var arabic  = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        for (var i = 0; i < 10; i++) {
            str = str.replace(new RegExp(persian[i], 'g'), i)
                     .replace(new RegExp(arabic[i], 'g'), i);
        }
        return str;
    }

    // ============================================================
    // نمایش پیام در فرم
    // ============================================================
    function showMessage(msgEl, text, type) {
        if (!msgEl) return;

        // پاک کردن timer قبلی اگر وجود دارد
        if (msgEl._spTimer) {
            clearTimeout(msgEl._spTimer);
            msgEl._spTimer = null;
        }

        msgEl.textContent = text;
        msgEl.className = 'sp-save-msg sp-msg-' + type; // success | error | loading

        // محو خودکار برای پیام‌های موفقیت و خطا
        if (type === 'success' || type === 'error') {
            var timeout = (type === 'success') ? SUCCESS_MSG_TIMEOUT : ERROR_MSG_TIMEOUT;
            msgEl._spTimer = setTimeout(function () {
                msgEl.textContent = '';
                msgEl.className = 'sp-save-msg';
            }, timeout);
        }
    }

    // ============================================================
    // تنظیم وضعیت دکمه (فعال/غیرفعال + متن)
    // ============================================================
    function setButtonState(btn, isLoading) {
        if (!btn) return;

        if (isLoading) {
            btn.disabled = true;
            if (!btn._spOriginalText) {
                btn._spOriginalText = btn.textContent;
            }
            btn.textContent = 'در حال ارسال...';
            btn.classList.add('sp-btn-loading');
        } else {
            btn.disabled = false;
            if (btn._spOriginalText) {
                btn.textContent = btn._spOriginalText;
            }
            btn.classList.remove('sp-btn-loading');
        }
    }

    // ============================================================
    // اعتبارسنجی امتیاز
    // ============================================================
    function validateScore(value) {
        if (value === '' || value === null || value === undefined) {
            return { valid: false, error: 'لطفاً هر دو امتیاز را وارد کنید.' };
        }

        var normalized = normalizeDigits(String(value).trim());
        var num = parseInt(normalized, 10);

        if (isNaN(num)) {
            return { valid: false, error: 'امتیاز باید عدد باشد.' };
        }
        if (num < 0) {
            return { valid: false, error: 'امتیاز نمی‌تواند منفی باشد.' };
        }
        if (num > MAX_SCORE) {
            return { valid: false, error: 'امتیاز نمی‌تواند بیشتر از ' + MAX_SCORE + ' باشد.' };
        }

        return { valid: true, value: num };
    }

    // ============================================================
    // استخراج پیام خطا از پاسخ سرور
    // ============================================================
    function extractErrorMessage(res) {
        if (!res) return 'خطای نامشخص';
        if (res.message) return res.message;
        if (res.data && res.data.message) return res.data.message;
        if (res.code) return res.code;
        return 'خطای نامشخص از سمت سرور';
    }

    // ============================================================
    // تابع اصلی ارسال پیش‌بینی (در window قابل دسترسی است)
    // ============================================================
    window.spSubmitPrediction = function (btn) {
        var form = btn.closest('.sp-prediction-form');
        if (!form) {
            console.error('[SP] فرم والد .sp-prediction-form پیدا نشد');
            return;
        }

        // جلوگیری از کلیک دوباره هنگام ارسال
        if (btn.disabled) return;

        var compId    = form.getAttribute('data-comp-id');
        var homeInput = form.querySelector('.sp-home-score');
        var awayInput = form.querySelector('.sp-away-score');
        var msgEl     = form.querySelector('.sp-save-msg');

        if (!compId || !homeInput || !awayInput) {
            console.error('[SP] ساختار فرم ناقص است');
            showMessage(msgEl, 'خطا در ساختار فرم', 'error');
            return;
        }

        // اعتبارسنجی
        var homeCheck = validateScore(homeInput.value);
        if (!homeCheck.valid) {
            showMessage(msgEl, homeCheck.error, 'error');
            homeInput.focus();
            return;
        }

        var awayCheck = validateScore(awayInput.value);
        if (!awayCheck.valid) {
            showMessage(msgEl, awayCheck.error, 'error');
            awayInput.focus();
            return;
        }

        // نرمال‌سازی مقدار ورودی (تبدیل اعداد فارسی به انگلیسی)
        homeInput.value = homeCheck.value;
        awayInput.value = awayCheck.value;

        // چک تنظیمات
        if (typeof sp_data === 'undefined') {
            showMessage(msgEl, 'خطای پیکربندی (sp_data یافت نشد)', 'error');
            console.error('[SP] sp_data تعریف نشده است. wp_localize_script اجرا نشده.');
            return;
        }

        // آماده‌سازی درخواست
        setButtonState(btn, true);
        showMessage(msgEl, 'در حال ذخیره...', 'loading');

        var payload = {
            competition_id:       parseInt(compId, 10),
            predicted_home_score: homeCheck.value,
            predicted_away_score: awayCheck.value
        };

        // ============================================================
        // ارسال با Fetch API
        // ============================================================
        fetch(sp_data.rest_url + 'prediction', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': sp_data.nonce,
                'Accept': 'application/json'
            },
            body: JSON.stringify(payload)
        })
        .then(function (response) {
            // پارس JSON همراه با وضعیت HTTP
            return response.json().then(function (data) {
                return { ok: response.ok, status: response.status, body: data };
            });
        })
        .then(function (result) {
            setButtonState(btn, false);

            if (result.ok && result.body && result.body.success) {
                showMessage(msgEl, '✓ پیش‌بینی شما ذخیره شد', 'success');
                // رویداد سفارشی برای افزونه‌ها/توسعه‌دهندگان
                form.dispatchEvent(new CustomEvent('sp:prediction-saved', {
                    detail: { competitionId: payload.competition_id, prediction: payload }
                }));
            } else {
                var errMsg = extractErrorMessage(result.body);
                showMessage(msgEl, errMsg, 'error');
                console.warn('[SP] خطای سرور:', result.body);
            }
        })
        .catch(function (err) {
            setButtonState(btn, false);
            showMessage(msgEl, 'خطای شبکه. لطفاً اتصال خود را بررسی کنید.', 'error');
            console.error('[SP] خطای fetch:', err);
        });
    };

    // ============================================================
    // ارسال با Enter از داخل فیلدهای امتیاز (UX بهتر)
    // ============================================================
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        var target = e.target;
        if (!target.classList) return;
        if (!target.classList.contains('sp-home-score') &&
            !target.classList.contains('sp-away-score')) return;

        e.preventDefault();
        var form = target.closest('.sp-prediction-form');
        if (!form) return;
        var btn = form.querySelector('.sp-submit-btn, button[onclick*="spSubmitPrediction"]');
        if (btn) window.spSubmitPrediction(btn);
    });

})();