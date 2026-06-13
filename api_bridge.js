// ============================================================
//  FinGuard Uganda — API Bridge (api_bridge.js)
//  FILE: finguard/api_bridge.js
//
//  Include this BEFORE the main app <script> in index.html:
//  <script src="api_bridge.js"></script>
//
//  This file replaces all localStorage calls with real
//  PHP API calls, while keeping the existing HTML working.
// ============================================================

// ── Configuration ─────────────────────────────────────────────
const API_BASE = window.location.origin + '/finguard/api';
// If your folder is named differently, change 'finguard' above.

// ── Token storage (localStorage for the session token only) ───
function getToken()         { return localStorage.getItem('fg_session_token') || ''; }
function setToken(t)        { localStorage.setItem('fg_session_token', t); }
function clearToken()       { localStorage.removeItem('fg_session_token'); }

// ── Core fetch wrapper ─────────────────────────────────────────
async function apiCall(endpoint, data = null, method = 'POST') {
    const url     = `${API_BASE}/${endpoint}`;
    const token   = getToken();
    const options = {
        method,
        headers: {
            'Content-Type':  'application/json',
            'Authorization': token ? `Bearer ${token}` : '',
        },
    };
    if (data && method !== 'GET') options.body = JSON.stringify(data);

    try {
        const resp = await fetch(url, options);
        const json = await resp.json();
        if (!json.success && json.error) {
            throw new Error(json.error);
        }
        return json;
    } catch (err) {
        // Surface error cleanly
        throw err;
    }
}

// ── Auth ──────────────────────────────────────────────────────

/** Returns user object on success, throws on failure */
async function apiLogin(phone, password) {
    const res = await apiCall('login.php', { phone, password });
    setToken(res.token);
    return res.user;
}

async function apiRegister(data) {
    const res = await apiCall('register.php', data);
    setToken(res.token);
    return res;
}

async function apiLogout() {
    try { await apiCall('pin.php?action=logout', {}); } catch(e) {}
    clearToken();
}

// ── PIN ───────────────────────────────────────────────────────

async function apiVerifyPin(pin) {
    return apiCall('pin.php?action=verify', { pin });
}

async function apiSetPin(oldPin, newPin) {
    return apiCall('pin.php?action=set', { old_pin: oldPin, new_pin: newPin });
}

// ── User / Wallet data ────────────────────────────────────────

async function apiGetProfile() {
    const url = `${API_BASE}/user.php?action=profile`;
    return apiFetchGet(url);
}

async function apiGetTransactions(limit = 50, offset = 0) {
    const url = `${API_BASE}/user.php?action=transactions&limit=${limit}&offset=${offset}`;
    return apiFetchGet(url);
}

async function apiGetGoals() {
    const url = `${API_BASE}/user.php?action=goals`;
    return apiFetchGet(url);
}

async function apiAddGoal(name, target, deadline = '') {
    return apiCall('user.php?action=add_goal', { name, target, deadline });
}

async function apiDepositGoal(goalId, amount, pin) {
    return apiCall('user.php?action=deposit_goal', { goal_id: goalId, amount, pin });
}

async function apiGetExpenses() {
    const url = `${API_BASE}/user.php?action=expenses`;
    return apiFetchGet(url);
}

async function apiAddExpense(description, amount, category) {
    return apiCall('user.php?action=add_expense', { description, amount, category });
}

async function apiReportScam() {
    return apiCall('user.php?action=scam_report', {});
}

async function apiCompleteLesson(lessonIndex, points) {
    return apiCall('user.php?action=complete_lesson', { lesson_index: lessonIndex, points });
}

async function apiGetBadges() {
    const url = `${API_BASE}/user.php?action=badges`;
    return apiFetchGet(url);
}

// ── Transactions ──────────────────────────────────────────────

async function apiDeposit(provider, phone, amount, momoCredentials = {}) {
    return apiCall('deposit.php', {
        provider, phone, amount,
        momo_sub_key:  momoCredentials.subKey  || '',
        momo_api_user: momoCredentials.apiUser || '',
        momo_api_key:  momoCredentials.apiKey  || '',
        momo_env:      momoCredentials.env     || 'sandbox',
    });
}

async function apiSend(recipientPhone, provider, amount, note, pin) {
    return apiCall('send.php', { recipient_phone: recipientPhone, provider, amount, note, pin });
}

async function apiWithdraw(provider, phone, amount, pin, disbCredentials = {}) {
    return apiCall('withdraw.php', {
        provider, phone, amount, pin,
        disb_sub_key:  disbCredentials.subKey  || '',
        disb_api_user: disbCredentials.apiUser || '',
        disb_api_key:  disbCredentials.apiKey  || '',
        momo_env:      disbCredentials.env     || 'sandbox',
    });
}

// ── GET helper with auth ──────────────────────────────────────
async function apiFetchGet(url) {
    const token = getToken();
    const resp  = await fetch(url, {
        headers: {
            'Authorization': token ? `Bearer ${token}` : '',
            'Content-Type':  'application/json',
        }
    });
    const json = await resp.json();
    if (!json.success && json.error) throw new Error(json.error);
    return json;
}

// ── Check if user is already logged in on page load ───────────
async function checkExistingSession() {
    if (!getToken()) return null;
    try {
        const res = await apiGetProfile();
        return res.user;
    } catch(e) {
        clearToken();
        return null;
    }
}

// ══════════════════════════════════════════════════════════════
//  INTEGRATION HOOKS
//  These override the original inline functions in index.html
//  to use the PHP API instead of localStorage.
// ══════════════════════════════════════════════════════════════

// Called by the login button
async function doLogin() {
    const phone = document.getElementById('ln-phone').value.trim();
    const pass  = document.getElementById('ln-pass').value;
    if (!phone || !pass) { toast('Enter phone and password', '⚠️'); return; }

    try {
        const user = await apiLogin(phone, pass);
        // Sync state from server
        state.userName      = user.name;
        state.userPhone     = user.phone;
        state.accountNumber = user.account_number;
        state.walletBalance = user.wallet_balance;
        state.totalIn       = user.total_in;
        state.totalOut      = user.total_out;
        state.points        = user.points;
        state.scamsBlocked  = user.scams_blocked;
        state.pin           = '____';   // PIN lives on server only

        document.getElementById('auth-screen').classList.add('hidden');
        showPinScreen('login');
    } catch(err) {
        toast(err.message || 'Login failed', '❌');
    }
}

// Called by the register button
async function doRegister() {
    const first  = document.getElementById('rg-first').value.trim();
    const last   = document.getElementById('rg-last').value.trim();
    const phone  = document.getElementById('rg-phone').value.trim();
    const nin    = document.getElementById('rg-nin').value.trim().toUpperCase();
    const pass   = document.getElementById('rg-pass').value;
    const pass2  = document.getElementById('rg-pass2').value;
    const agree  = document.getElementById('rg-agree').checked;

    if (!first || !last || !phone || !nin) { toast('Fill all fields', '⚠️'); return; }
    if (phone.length < 10)  { toast('Enter valid phone number', '⚠️'); return; }
    if (nin.length < 14)    { toast('NIN must be 14 characters', '⚠️'); return; }
    if (pass !== pass2)     { toast('Passwords do not match', '❌'); return; }
    if (pass.length < 6)    { toast('Password 6+ characters', '⚠️'); return; }
    if (!agree)             { toast('Accept Terms of Service', '⚠️'); return; }

    try {
        const res = await apiRegister({ first_name: first, last_name: last, phone, nin, password: pass });
        state.userName      = res.user.name;
        state.userPhone     = res.user.phone;
        state.accountNumber = res.user.account_number;
        state.walletBalance = 0;
        state.pin           = '____';

        document.getElementById('auth-screen').classList.add('hidden');
        showPinScreen('setup');
    } catch(err) {
        toast(err.message || 'Registration failed', '❌');
    }
}

// Override PIN verification to use API
const _origProcessPinInput = window.processPinInput;
window.processPinInput = async function() {
    if (pinMode === 'setup') {
        pinSetupFirst = pinBuf; pinBuf = '';
        document.getElementById('pin-subtext').textContent = 'Confirm your PIN';
        updatePinDots('pin-dots','pd');
        pinMode = 'setup2'; return;
    }
    if (pinMode === 'setup2') {
        if (pinBuf !== pinSetupFirst) {
            document.getElementById('pin-error').textContent = 'PINs do not match.';
            for(let i=0;i<4;i++){const d=document.getElementById('pd'+i);if(d)d.className='pin-dot error';}
            pinBuf=''; setTimeout(()=>{updatePinDots('pin-dots','pd');document.getElementById('pin-error').textContent='';},700);
            return;
        }
        try {
            await apiSetPin('', pinBuf);   // first-time: no old PIN needed
            document.getElementById('pin-screen').classList.add('hidden');
            initApp(); toast('PIN set! Welcome to FinGuard 🎉','🔐');
        } catch(e) { toast(e.message,'❌'); }
        return;
    }
    // Normal login PIN check via API
    try {
        await apiVerifyPin(pinBuf);
        document.getElementById('pin-screen').classList.add('hidden');
        initApp();
    } catch(e) {
        document.getElementById('pin-error').textContent = 'Wrong PIN. Try again.';
        for(let i=0;i<4;i++){const d=document.getElementById('pd'+i);if(d)d.className='pin-dot error';}
        pinBuf='';
        setTimeout(()=>{updatePinDots('pin-dots','pd');document.getElementById('pin-error').textContent='';},700);
    }
};

// Sync transactions from DB on wallet open
window._origRenderTxList = window.renderTxList;
window.renderTxList = async function() {
    try {
        const res = await apiGetTransactions(50);
        state.transactions = res.transactions;
        // Call the original renderer with fresh data
        if (window._origRenderTxList) window._origRenderTxList();
    } catch(e) {
        console.warn('Could not load transactions from API:', e.message);
        if (window._origRenderTxList) window._origRenderTxList();
    }
};

// Override addExpense
window._origAddExpense = window.addExpense;
window.addExpense = async function() {
    const desc = document.getElementById('exp-desc').value.trim();
    const amt  = parseFloat(document.getElementById('exp-amt').value) || 0;
    const cat  = document.getElementById('exp-cat').value;
    if (!desc || !amt) { toast('Fill in description and amount','⚠️'); return; }
    try {
        await apiAddExpense(desc, amt, cat);
        document.getElementById('exp-desc').value = '';
        document.getElementById('exp-amt').value  = '';
        toast('Expense recorded! 💸','✅');
        renderExpenses();
    } catch(e) { toast(e.message,'❌'); }
};

// Override addGoal
window.addGoal = async function() {
    const name   = document.getElementById('goal-name').value.trim();
    const target = parseFloat(document.getElementById('goal-target').value) || 0;
    const date   = document.getElementById('goal-date').value;
    if (!name || !target) { toast('Enter goal name and target','⚠️'); return; }
    try {
        const res = await apiAddGoal(name, target, date);
        state.goals.push({ id: res.id, name: res.name, emoji: res.emoji, target: res.target, saved: 0, date });
        document.getElementById('goal-name').value   = '';
        document.getElementById('goal-target').value = '';
        renderGoals(); updateDashboard();
        toast('Goal created! 🎯','✅');
    } catch(e) { toast(e.message,'❌'); }
};

// Override scam reporting
window._origSubmitBou = window.submitBou;
window.submitBou = async function() {
    try {
        await apiReportScam();
        toast('Report submitted to BoU Fraud Unit 🏛️','🏛️');
        document.getElementById('bou-section').style.display='none';
    } catch(e) { toast(e.message,'❌'); }
};

// Override lesson completion
window._origCompleteLesson = window.completeLesson;
window.completeLesson = async function(i) {
    try {
        const res = await apiCompleteLesson(i, LESSONS[i].pts);
        state.points = res.points;
        toast('Lesson complete! +' + LESSONS[i].pts + ' pts','📚');
    } catch(e) { toast(e.message,'❌'); }
    closeLesson();
};

// Load profile data on app init
window._origInitApp = window.initApp;
window.initApp = async function() {
    // Load full profile from server
    try {
        const res = await apiGetProfile();
        const u   = res.user;
        state.walletBalance = u.wallet_balance;
        state.totalIn       = u.total_in;
        state.totalOut      = u.total_out;
        state.points        = u.points;
        state.scamsBlocked  = u.scams_blocked;
        state.userName      = u.name;
        state.userPhone     = u.phone;
        state.accountNumber = u.account_number;
    } catch(e) {
        console.warn('Could not load profile:', e.message);
    }
    if (window._origInitApp) window._origInitApp();
};

// Auto-login check on page load
document.addEventListener('DOMContentLoaded', async () => {
    const user = await checkExistingSession();
    if (user) {
        state.userName      = user.name;
        state.userPhone     = user.phone;
        state.accountNumber = user.account_number;
        state.walletBalance = user.wallet_balance;
        state.totalIn       = user.total_in;
        state.totalOut      = user.total_out;
        state.points        = user.points;
        state.scamsBlocked  = user.scams_blocked;

        document.getElementById('auth-screen').classList.add('hidden');
        showPinScreen('login');
    }
    // If no session, the auth screen stays visible (default)
});
