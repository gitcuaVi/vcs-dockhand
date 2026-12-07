let client;
let mipbxUserInfo;
let freshdeskUserInfo;
let intervalGlobalDuation;
let currentTicket;
// var io = require('socket.io-client');
const actionTMP = {};
let isWebRTC = false;
let socket = null;
let did = null;
// init();
const callbackTriggerDialer = function (event) {
    try {
        const data = event.helper.getData();
        console.log("--- NHẬN DỮ LIỆU CUỘC GỌI ---", data);
        alert("Đang gọi số: " + data.number);
    } catch (err) {
        console.error("Lỗi lấy dữ liệu từ event:", err);
    }
};

document.onreadystatechange = function () {
    if (document.readyState === 'complete') {
        init();
    }
};
const customSelect = document.querySelector(".custom-select");
const selectBtn = document.querySelector(".select-button");

const selectedValue = document.querySelector(".selected-value");
const optionsList = document.querySelectorAll(".select-dropdown li");
async function init() {
    client = await app.initialized();
    console.log(client);
    client.events.on('app.activated', async () => {
        console.log("1. App đã Activated");

        // Xóa bớt các listener cũ nếu có (tránh đăng ký chồng chéo khi refresh app)
        // Sau đó đăng ký mới
        try {
            await client.events.on("cti.triggerDialer", callbackTriggerDialer);
            console.log("2. Đã đăng ký cti.triggerDialer thành công với Origin chuẩn");
        } catch (err) {
            console.error("Lỗi đăng ký CTI:", err);
        }

        initSelectFW();
    });
    // client.events.on('app.activated', initSelectFW);
    initApp();
    client.instance.receive(initReceiveData);
    // client.events.on("cti.triggerDialer", callbackTriggerDialer);
}
async function initSelectFW(params) {
    const fwSelect = document.getElementById('select-did');
    if (!fwSelect) return;
    // Đợi trình duyệt định nghĩa xong thẻ fw-select từ CDN
    customElements.whenDefined('fw-select').then(async () => {
        if (fwSelect.componentOnReady) {
            await fwSelect.componentOnReady();
        }
    });
}
async function initApp() {
    setDurationAutoIncrement();
    selectBtn.addEventListener("click", () => {
        // add/remove active class on the container element
        customSelect.classList.toggle("active");
        // update the aria-expanded attribute based on the current state
        selectBtn.setAttribute(
            "aria-expanded",
            selectBtn.getAttribute("aria-expanded") === "true" ? "false" : "true"
        );
    });

    optionsList.forEach((option) => {
        function handler(e) {
            // Click Events
            if (e.type === "click" && e.clientX !== 0 && e.clientY !== 0) {
                // console.log(this.children);
                // selectedValue.textContent = this.children[1].textContent;
                selectedValue.innerHTML = this.children[1].innerHTML;
                customSelect.classList.remove("active");
                let statustext = this.textContent.replace(/\s/g, '');
                if (statustext === 'Offline') {
                    unregisterWebRTC();
                } else {
                    registerWebRTC();
                }
            }
            // Key Events
            // if (e.key === "Enter") {
            //   console.log(this.textContent);
            //   selectedValue.textContent = this.textContent;
            //   customSelect.classList.remove("active");
            // }
        }

        option.addEventListener("keyup", handler);
        option.addEventListener("click", handler);
    });

    // await clearDataStorage('user-info');
    document.getElementById('msg-login').setAttribute('open', false);
    mipbxUserInfo = await getDataStorage('user-info');
    console.log('mipbxUserInfo init app: ', mipbxUserInfo);
    if (mipbxUserInfo !== null) {
        console.log('initapp', mipbxUserInfo);
        loadViewCallCenter();
    } else {
        // await loadViewLogin();
        console.log('vao day 1');
        document.getElementById('btnRetry').addEventListener('fwClick', retryLogin);
        await retryLogin();
    }
}
function loadViewLogin() {
    // console.log('Load View Login');
    document.getElementsByTagName('call-login')[0].classList.remove('hidden');
    document.getElementsByClassName('main')[0].classList.add('hidden');
    document.getElementsByTagName('call-verify')[0].classList.add('hidden');
    document.getElementById('btnLoginAcc').addEventListener('fwClick', loginUser);
    document.getElementById('queue-list').innerHTML = '';
    // renderHTMLVerifyKey();
    // document.getElementsByTagName('call-verify')[0].classList.remove('hidden');
    return true;
}
async function loadViewCallCenter() {
    removeSelectTab();
    setSelectTab();
    // setSelectTab();
    setKeyboard();
    if (mipbxUserInfo.device === 'webrtc') {
        await registerWebRTC();
        document.getElementsByClassName('custom-select')[0].classList.remove('hide');
    }
    await renderHTMLQueues(null);
    await listenEvent();
    // console.log('Load View After Login');
    client.instance.resize({ height: "450px" });
    document.getElementById('ext-num').innerText = '- ' + mipbxUserInfo.extension + ((mipbxUserInfo.device == 'softphone') ? ' [Softphone]' : '');
    await initEvents();

    const rupeeData = [
        { value: 'MEETING', text: 'MEETING' },
        { value: 'WC', text: 'WC' },
        { value: 'LUNCH', text: 'LUNCH' },
    ];


    const currency = document.getElementById(`reason-all`);
    // if (!currency.dataset.listener) {
    //   currency.options = rupeeData;
    //   currency.addEventListener('fwChange', (e) => actionAll(e, 'aux'));
    //   currency.dataset.listener = "true";
    // }

    currency.options = rupeeData;
    // currency.removeEventListener('fwChange', onReasonAllChange);
    // currency.addEventListener('fwChange', onReasonAllChange);

    document.getElementsByClassName('main')[0].classList.add('hidden');
    document.getElementsByTagName('call-logged')[0].classList.remove('hidden');
    document.getElementById('btnHangupCall').addEventListener('click', hangupCall);
    document.getElementById('btnAnswerCall').addEventListener('click', answerCall);
    document.getElementById('btnMute').addEventListener('click', muteCall);
    document.getElementById('btnKeypad').addEventListener('click', viewDialPad);
    document.getElementById('btnHold').addEventListener('click', holdCall);
    // document.getElementById('clear-input').addEventListener('click', clearInput);
    return true;
}
async function retryLogin() {
    console.log('vao day 2');
    document.getElementById('btnRetry').setAttribute('loading', 'loading');
    document.getElementById('queue-list').innerHTML = '';
    document.getElementById('hotdeskSelect').removeAttribute('state');
    document.getElementById('deviceSelect').removeAttribute('state');
    document.getElementById('msg-login').setAttribute('open', false);
    await getLoggedInUserData();
    console.log('mipbxUserInfo: ', mipbxUserInfo);
    // console.log({ fd_email: mipbxUserInfo.freshdesk_email, fd_userId:  mipbxUserInfo.freshdesk_id });
    try {
        let responseLogin = await client.request.invokeTemplate('loginUser', { body: JSON.stringify({ fd_email: mipbxUserInfo.freshdesk_email, fd_userId: mipbxUserInfo.freshdesk_id }) });
        responseLogin = await parseDataResponse(responseLogin);
        console.log('responseLogin', responseLogin)
        let data = responseLogin.success;
        if (data.user.type === 'hotdesk' && data.user.extension === null) {
            document.getElementById('btnHotdesk').addEventListener('fwClick', updateUserCTI);
            document.getElementById('deviceSelect').addEventListener('fwChange', changeDeviceCTI);
            document.getElementsByClassName('main')[0].classList.add('hidden');
            mipbxUserInfo.list_extension_fixed = data.user.list_extension_fixed;
            mipbxUserInfo.list_extension_webrtc = data.user.list_extension_webrtc;
            mipbxUserInfo.list_did = data.user.list_did;

            console.log('vao day 3');
            document.getElementById('btnRetry').removeAttribute('loading', 'loading');
            document.getElementsByTagName('call-login')[0].classList.remove('hidden');

            document.getElementById('deviceSelect').classList.remove('hidden');
            document.getElementById('btnHotdesk').classList.remove('hidden');

            //bấm nút reload -> load lại danh sách extension sau khi cập nhật;
            // var deviceSelect = document.getElementById('deviceSelect').value;
            // var dataHotdesk = document.getElementById('hotdeskSelect');
            // dataHotdesk.options = [];
            // if (deviceSelect && deviceSelect == 'softphone') {
            //   dataHotdesk.options = mipbxUserInfo.list_extension_fixed;
            // } else {
            //   dataHotdesk.options = mipbxUserInfo.list_extension_webrtc;
            // }

            // Gán device sau khi cập nhật bên contact
            if (data.user.device === 'webrtc') {
                document.getElementById('deviceSelect').value = 'webrtc';
                await changeDeviceCTI();
            } else {
                document.getElementById('deviceSelect').value = 'softphone';
                await changeDeviceCTI();
            }
        }
        else {
            console.log('vao day 4');
            document.getElementById('btnRetry').removeAttribute('loading', 'loading');
            console.log('data:', data);
            if (typeof data.data !== 'undefined' && data.data !== null) {
                await setWebRTCData(data.data);
            }
            // if (data.user.type == 'fixdesk') {
            //   document.getElementById('btnLogoutAcc').classList.add('hidden');
            // }
            mipbxUserInfo.extension = data.user.extension;
            mipbxUserInfo.agentid = data.user.agentid;
            mipbxUserInfo.groupid = data.user.groupId;
            mipbxUserInfo.secret = data.user.secret;
            mipbxUserInfo.queues = data.user.queues;
            mipbxUserInfo.queue_config = data.user.queue_config;
            mipbxUserInfo.connector_server = data.user.connector_server;
            mipbxUserInfo.type = data.user.type;
            mipbxUserInfo.device = data.user.device;
            mipbxUserInfo.list_did = data.user.list_did;
            await getDomainName();
            console.log(mipbxUserInfo);
            document.getElementsByTagName('call-login')[0].classList.add('hidden');
            await setDataStorage('user-info', mipbxUserInfo);
            await loadViewCallCenter();
            document.getElementById('hotdeskSelect').value = '';
            document.getElementById('hotdeskSelect').options = [];
            document.getElementById('deviceSelect').value = '';
        }
    } catch (e) {
        console.error("Login failed:", e);
        // console.log('e: ',e);
        document.getElementsByTagName('call-login')[0].classList.remove('hidden');
        document.getElementsByClassName('main')[0].classList.add('hidden');
        // document.getElementsByTagName('call-verify')[0].classList.add('hidden');
        let error = JSON.parse(e.response);
        console.log('Error:', error);
        document.getElementById('msg-login').innerHTML = error.error.errors.info;
        document.getElementById('msg-login').setAttribute('open', true);
        console.log('vao day 5');
        document.getElementById('btnRetry').removeAttribute('loading', 'loading');
        document.getElementById('hotdeskSelect').classList.add('hidden');
        document.getElementById('deviceSelect').classList.add('hidden');
        document.getElementById('btnHotdesk').classList.add('hidden');
    }
}
function changeDeviceCTI() {
    console.log('---------------changeDeviceCTI------------');
    // console.log(this.value);
    let dataHotdesk = document.getElementById('hotdeskSelect');
    dataHotdesk.options = [];
    dataHotdesk.value = '';
    if (this.value === 'softphone') {
        dataHotdesk.options = mipbxUserInfo.list_extension_fixed;
    } else if (this.value === 'webrtc') {
        dataHotdesk.options = mipbxUserInfo.list_extension_webrtc;
    }

    let deviceSelect = document.getElementById('deviceSelect');
    // console.log('deviceSelect', deviceSelect.value);
    if (deviceSelect.value === 'softphone') {
        dataHotdesk.options = mipbxUserInfo.list_extension_fixed;
    } else if (deviceSelect.value === 'webrtc') {
        dataHotdesk.options = mipbxUserInfo.list_extension_webrtc;
    }
    document.getElementById('hotdeskSelect').classList.remove('hidden');
}
async function updateUserCTI() {
    console.log('updateUserCTI');
    const choose_extension = document.getElementById('hotdeskSelect').value;
    const choose_device = document.getElementById('deviceSelect').value;
    console.log(choose_extension);
    // document.getElementsByClassName('main')[0].classList.remove('hidden');
    document.getElementById('btnHotdesk').setAttribute('loading', 'loading');
    if (choose_extension !== '' && choose_device !== '') {
        // document.getElementsByClassName('main')[0].classList.add('hidden');
        let params = {
            fd_email: mipbxUserInfo.freshdesk_email,
            fd_userid: mipbxUserInfo.freshdesk_id,
            extension: choose_extension,
            device: choose_device,
        }
        console.log(params);
        try {
            let responseData = await client.request.invokeTemplate('updateUserCTI', { body: JSON.stringify(params) });
            // let responseData = await client.request.invokeTemplate('updateUserCTI', (params));
            responseData = await parseDataResponse(responseData);
            console.log('responseData', responseData)
            await retryLogin();
        } catch (errHotdesk) {
            errHotdesk = await parseDataResponse(errHotdesk);
            document.getElementById('msg-login').innerHTML = errHotdesk.message;
            document.getElementById('msg-login').setAttribute('open', true);
        }
        document.getElementById('btnHotdesk').removeAttribute('loading');
    } else {
        // document.getElementsByClassName('main')[0].classList.add('hidden');
        if (choose_extension === '' && choose_device !== '') {
            document.getElementById('msg-login').innerHTML = 'Please choose extension';
            document.getElementById('hotdeskSelect').setAttribute('state', 'warning');
        } else if (choose_extension !== '' && choose_device === '') {
            document.getElementById('msg-login').innerHTML = 'Please choose device type';
            document.getElementById('deviceSelect').setAttribute('state', 'warning');
        } else {
            document.getElementById('msg-login').innerHTML = 'Please choose all required information';
            document.getElementById('hotdeskSelect').setAttribute('state', 'warning');
            document.getElementById('deviceSelect').setAttribute('state', 'warning');
        }
        document.getElementById('msg-login').setAttribute('open', true);
        document.getElementById('btnHotdesk').removeAttribute('loading');
    }
}
async function loginUser() {
    const email = document.getElementById('input-email').value;
    const password = document.getElementById('input-password').value;
    if (email === '' || password === '') {
        document.getElementById('msg-login').innerHTML = 'Email or password is required';
        document.getElementById('msg-login').setAttribute('open', true);
        document.getElementById('input-email').setAttribute('state', 'warning');
        document.getElementById('input-password').setAttribute('state', 'warning');
    } else {
        // console.log(email, password);
        document.getElementById('input-email').setAttribute('disabled', 'disabled');
        document.getElementById('input-password').setAttribute('disabled', 'disabled');
        document.getElementById('btnLoginAcc').setAttribute('loading', 'loading');
        try {
            let responseLogin = await client.request.invokeTemplate('loginUser', { body: JSON.stringify({ email: email, password: password }) });
            responseLogin = await parseDataResponse(responseLogin);
            let data = responseLogin.success;

            mipbxUserInfo = {
                email: data.user.email,
                agentid: data.user.agentid,
                groupid: data.user.groupId,
                is_hotdesk: data.user.is_hotdesk,
                userlog_id: data.user_log.id,
                extension: data.user.extension,
                secret: data.user.secret,
                queues: data.user.queues,
                queue_config: data.user.queue_config,
                connector_server: data.user.connector_server,
                mipbx_token: data.token,
                list_did: data.user.list_did
            }
            await getLoggedInUserData();
            await getDomainName();
            if (typeof data.data !== 'undefined') {
                await setWebRTCData(data.data);
                // isWebRTC = true;
            }
            document.getElementById('btnLoginAcc').removeAttribute('loading');
            document.getElementById('input-email').removeAttribute('disabled');
            document.getElementById('input-password').removeAttribute('disabled');
            // var iconVariant = document.getElementById('select-did');
            // iconVariant.options = iconDataSource;
            // if (data.user.token_freshdesk != null) {
            //   mipbxUserInfo.api_key = btoa(data.user.token_freshdesk);
            //   document.getElementsByTagName('call-login')[0].classList.add('hidden');
            //   await loadViewCallCenter();
            // } else {
            //   mipbxUserInfo.api_key = null;
            //   document.getElementsByTagName('call-login')[0].classList.add('hidden');
            //   await renderHTMLVerifyKey();
            // }

            // mipbxUserInfo.api_key = btoa(data.user.token_freshdesk);
            mipbxUserInfo.api_key = 'null';
            document.getElementsByTagName('call-login')[0].classList.add('hidden');
            await loadViewCallCenter();

            // await registerWebRTC();
            // await setDataStorage('rtcdata', data.data);
            await setDataStorage('user-info', mipbxUserInfo);
            // console.log(mipbxUserInfo);
        } catch (errLoginUser) {
            console.log(errLoginUser);
            errLoginUser = await parseDataResponse(errLoginUser);
            console.log(errLoginUser);
            document.getElementById('msg-login').innerHTML = errLoginUser.error.errors.info;
            document.getElementById('msg-login').setAttribute('open', true);
            document.getElementById('btnLoginAcc').removeAttribute('loading');
            document.getElementById('input-email').removeAttribute('disabled');
            document.getElementById('input-password').removeAttribute('disabled');
            document.getElementById('input-email').setAttribute('state', 'warning');
            document.getElementById('input-password').setAttribute('state', 'warning');
        }
    }
    // client.db.set('user-info',{responseLogin}).then;
    // console.log(ttt);
    // console.log('123123131',client);
    // client.db.set('user-info',info, {ttl: 60*60*12}).then((data)=>{
    //   console.log(data);
    // },(err)=>{
    //   console.log(err);
    // });
}
async function logoutUser() {
    console.log('------------logout--------------', mipbxUserInfo);
    const options = { body: JSON.stringify({ email: mipbxUserInfo.freshdesk_email, type: 'freshdesk' }) };
    console.log('op', options);
    console.log('mipbxUserInfo ', mipbxUserInfo);
    let found = false;

    const featureItems = document.getElementsByClassName('feature-item-queue');
    Array.from(featureItems).forEach((item) => {
        const childElements = item.querySelectorAll('div');
        for (const child of childElements) {
            if (child.classList.contains('option-queue')) {
                found = true;
                break;
            }
        }
    })
    if (found) {
        await actionAll(null, 'logout');
    }
    // if (!found) {
    document.getElementsByTagName('call-logged')[0].classList.add('hidden');
    document.getElementsByTagName('call-verify')[0].classList.add('hidden');
    document.getElementsByClassName('main')[0].classList.remove('hidden');
    try {
        const response = await client.request.invokeTemplate('logoutUser', options);
        console.log('1222');
        document.getElementById('ext-num').innerText = '- ' + mipbxUserInfo.extension + ((mipbxUserInfo.device === 'softphone') ? ' [Softphone]' : '');
        console.log('response', response);
        if (mipbxUserInfo.device === 'webrtc') {
            console.log('webrtc', webRTC);
            webRTC.unregister();
            // await webPhone.phone.registerer.unregister();
            console.log("✅ Unregister completed successfully");
            console.log(webRTC.UserAgent)
            setTimeout(() => {
                document.getElementById('msg-error').setAttribute('open', false);
            }, 1000);
        }

        await clearDataStorage('user-info');
        await clearDataStorage('rtcdata');
        await clearDataStorage('current-call');
        document.getElementById('btn-click-to-call').removeEventListener('click', clickToCall);
        document.getElementById('btnLogoutAcc').removeEventListener('click', logoutUser);
        document.getElementById('btnLoginAll').removeEventListener('click', actionAllLogin);
        document.getElementById('btnACWAll').removeEventListener('click', actionAllAcw);
        document.getElementById('btnResumAll').removeEventListener('click', actionAllResume);
        document.getElementById('btnLogoutAll').removeEventListener('click', actionAllLogout);
        document.getElementById('btn-currentcall').removeEventListener('click', viewCurrentCall);
        document.getElementById('btn-back-dialpad').removeEventListener('click', viewDialPad);
        document.getElementById('btn-back-dialpad2').removeEventListener('click', viewDialPad);
        document.getElementById('btn-ticket-box').removeEventListener('click', viewTicket)
        // Clear current call UI and stop listening to socket events
        try {
            currentTicket = null;
            if (typeof intervalGlobalDuation !== 'undefined' && intervalGlobalDuation) {
                clearInterval(intervalGlobalDuation);
                intervalGlobalDuation = null;
            }
            const fdId = mipbxUserInfo ? mipbxUserInfo.freshdesk_id : null;
            if (document.getElementById('cur-contact-name')) document.getElementById('cur-contact-name').innerText = '';
            if (document.getElementById('cur-phone-num')) document.getElementById('cur-phone-num').innerText = '';
            if (document.getElementById('cur-status-call')) document.getElementById('cur-status-call').innerText = '';
            if (document.getElementById('call-duration')) document.getElementById('call-duration').innerText = '';
            if (document.getElementById('btn-ticket-box')) document.getElementById('btn-ticket-box').classList.add('hidden');
            if (document.getElementById('current-call')) document.getElementById('current-call').classList.add('hidden');
            if (document.getElementById('dial-pad')) document.getElementById('dial-pad').classList.remove('hidden');
            if (document.getElementById('not-call')) document.getElementById('not-call').classList.add('hidden');
            if (document.getElementById('btn-currentcall')) document.getElementById('btn-currentcall').classList.remove('hidden');
            if (document.getElementById('btn-back-dialpad')) document.getElementById('btn-back-dialpad').classList.add('hidden');
            if (document.getElementById('btn-back-dialpad2')) document.getElementById('btn-back-dialpad2').classList.add('hidden');
            // if (document.getElementById('not-call')) document.getElementById('not-call').classList.remove('hidden');

            if (socket) {
                try {
                    socket.off('callEvent');
                    socket.off('connected');
                    socket.off('changeStatusAgent');
                    socket.off('ringing2');
                    if (fdId) socket.off(`ticketBox${fdId}`);
                    socket.off('getStatusMember');
                    socket.disconnect();
                } catch (e) {
                    console.warn('Error while removing socket listeners', e);
                }
                socket = null;
            }
        } catch (errClearUI) {
            console.warn('Error clearing current-call UI on logout', errClearUI);
        }

        // await loadViewLogin();
        await retryLogin();
        document.getElementsByClassName('main')[0].classList.add('hidden');

    } catch (errLogoutUser) {
        console.log(errLogoutUser);
        document.getElementsByClassName('main')[0].classList.add('hidden');
    }
    // } 
    // else {
    //   document.getElementById('msg-error-setting').innerText = "Notice!! Please logout queue to sign-out account.";
    //   document.getElementById('msg-error-setting').setAttribute('open', true);
    //   setTimeout(() => { document.getElementById('msg-error-setting').setAttribute('open', false); }, 3000);

    // }

}
async function actionAll(event, action) {
    const featureItems = document.getElementsByClassName('feature-item-queue');
    const queues = [];
    const reason = {};
    Array.from(featureItems).forEach((item) => {
        const el = item.querySelector('.col-queue');
        if (el) {
            console.log('el', el.id);
            if (el.id.match('acw') !== null) {
                reason[el.dataset.queue] = 'acw';
            } else if (el.id.match('aux') !== null) {
                reason[el.dataset.queue] = 'aux';
            } else if (el.id.match('resume') !== null) {
                reason[el.dataset.queue] = 'resume';
            }
            queues.push(el.dataset.queue);
        }
    })
    const queuesGlobal = mipbxUserInfo.queues ? mipbxUserInfo.queues.split(',') : [];
    console.log('queuesGlobal', queuesGlobal);
    const exist = queuesGlobal.filter(x => queues.includes(x));
    console.log('exist', exist);
    const notExist = queuesGlobal.filter(x => !queues.includes(x));
    console.log('notExist', notExist);
    console.log('actionAll', action, queues);
    // console.log('mipbxUserInfo', mipbxUserInfo);
    console.log('reason', reason);
    switch (action) {
        case 'logout':
            if (exist.length > 0) {
                for (const queue of exist) {
                    await actionQueue(queue, 'logout');
                }
            } else {
                showToast('You are not login any queue', 'error');
            }
            break;
        case 'login':
            if (notExist.length > 0) {
                for (const queue of notExist) {
                    await actionQueue(queue, 'login');
                }
            } else {
                showToast('You already login all queue', 'error');
            }
            break;
        case 'acw':
            if (exist.length > 0) {
                for (const queue of exist) {
                    if (reason[queue] === 'acw') {
                        await actionPause(queue, 'acw');
                    }
                }
            }
            else {
                showToast('You are not in pause status any queue', 'error');
            }
            break;
        case 'aux':
            if (exist.length > 0) {
                for (const queue of exist) {
                    if (reason[queue] === 'acw' || reason[queue] === 'aux') {
                        await actionPause(queue, 'aux', event.detail.value);
                    }
                }
            } else {
                showToast('You are not in pause status any queue', 'error');
            }
            break;
        case 'resume':
            if (exist.length > 0) {
                for (const queue of exist) {
                    if (reason[queue] === 'resume') {
                        await actionPause(queue, 'resume');
                    }
                }
            } else {
                showToast('You are not in pause status any queue', 'error');
            }
            break;
    }
}
async function actionPause(queue, action, reason = null) {
    let params = {
        extension: mipbxUserInfo.extension,
        agentId: mipbxUserInfo.agentid,
        secret: mipbxUserInfo.secret,
        queue: queue
    }
    if (action == 'acw') {
        params.reason = 'ACW';
        params.pause = true;
    } else if (action == 'aux') {
        params.reason = reason || 'AUX';
        params.pause = true;
        document.getElementById(`popover-aux-all`).hide();
    } else if (action == 'resume') {
        params.reason = '';
        params.pause = false;
    }

    actionTMP.reason = 'ACW';
    const options = { body: JSON.stringify(params) };
    console.log(params);
    document.querySelector(`#parent-queue-${queue} .loading-queues`).classList.remove('hidden');
    document.querySelector(`#parent-queue-${queue} .option-queue`).classList.add('hidden');
    try {
        const optionsQ = document.getElementById(`parent-queue-${queue}`);
        optionsQ.removeChild(optionsQ.lastChild)
        let resPauseAUX = await client.request.invokeTemplate('pauseQueue', options);
        resPauseAUX = await parseDataResponse(resPauseAUX);
        document.querySelector(`#parent-queue-${queue} .loading-queues`).classList.add('hidden');
        console.log(resPauseAUX);
    } catch (errPauseAUX) {
    }
}
async function actionQueue(queue, action) {
    console.log('actionQueue', queue, action);
    let params = {
        queue: queue,
        extension: mipbxUserInfo.extension,
        agentId: mipbxUserInfo.agentid,
        secret: mipbxUserInfo.secret
    }
    let templateType = action === 'logout' ? 'logoutQueue' : 'loginQueue';
    const options = { body: JSON.stringify(params) };
    const elementQ = document.getElementById(`btn-login-logout-${queue}`);
    const oldTemp = elementQ.innerHTML;
    elementQ.style.pointerEvents = 'none';
    elementQ.innerHTML = '<i class="fa fa-spin fa-spinner"></i>';
    try {
        if (templateType === 'logoutQueue') {
            const optionsQ = document.getElementById(`parent-queue-${queue}`);
            optionsQ.removeChild(optionsQ.lastChild)
        }
        let resLoginQueue = await client.request.invokeTemplate(templateType, options);
        resLoginQueue = parseDataResponse(resLoginQueue);
        elementQ.style.pointerEvents = 'auto';
        if (resLoginQueue.code === 400) {
            elementQ.innerHTML = oldTemp;
            document.getElementById('msg-error-2').innerText = resLoginQueue.result.message;
            document.getElementById('msg-error-2').setAttribute('open', true);
            setTimeout(() => { document.getElementById('msg-error-2').setAttribute('open', false); }, 2000);
        } else {
            return true;
        }
    }
    catch (errLoginQueue) {
    }
}
async function updateAPIKey() {
    // console.log('KzgDpVKeDizWGqSqFoP2');
    const api_key = document.getElementById('input-apikey').value;
    // console.log(api_key);
    if (api_key !== "") {
        const options = { body: JSON.stringify({ token: mipbxUserInfo.mipbx_token, user_api_key: api_key }) };
        // try {
        await client.request.invokeTemplate('updateAPIKey', options);
        // console.log(resUpdate);
        mipbxUserInfo.api_key = btoa(api_key);
        await setDataStorage('user-info', mipbxUserInfo);
        document.getElementsByTagName('call-verify')[0].innerHTML = '';
        document.getElementsByTagName('call-verify')[0].classList.add('hidden');
        await loadViewCallCenter();
    } else {
        document.getElementById('msg-apikey').innerHTML = 'API Key is required';
        // console.log('12321');
        document.getElementById('msg-apikey').setAttribute('open', true);
    }
}
async function getStatusExtension() {
    const options = {
        context: {
            "secret": mipbxUserInfo.secret,
            "extension": mipbxUserInfo.extension
        }
    };
    // try {
    let resStatus = await client.request.invokeTemplate('getStatusExtension', options);
    resStatus = await parseDataResponse(resStatus);
    setStatusAgent(resStatus.status);
    document.getElementById('agent-name').innerText = mipbxUserInfo.freshdesk_name;
}
function listenEvent() {
    console.log('listen event');

    if (typeof io === 'undefined') {
        console.warn('socket.io client not available');
        return;
    }

    // ✅ Chỉ tạo socket 1 lần duy nhất
    if (!socket) {
        try {
            socket = io('https://freshdesk-connector.t-plus.vn/', {
                transports: ['websocket'],
                reconnection: true,
                reconnectionAttempts: Infinity,
                reconnectionDelay: 1000
            });
            console.log('Socket initialized');
        } catch (e) {
            console.error('Error initializing socket connection', e);
            return;
        }
    }

    // ✅ Luôn remove listeners cũ trước khi attach lại
    socket.off();

    // ===========================
    // SOCKET EVENTS
    // ===========================

    socket.on('connect', () => {
        console.log('Socket connected');
    });

    socket.on('connect_error', (err) => {
        console.error('❌ CONNECT ERROR:', err.message);
        showToast('Không thể kết nối tới server CTI!', 'error');
    });

    socket.on('error', (err) => {
        console.error('❌ SOCKET ERROR:', err);
        showToast('Lỗi kết nối server CTI!', 'error');
    });

    socket.on('connected', async function () {
        console.log('connected socket');
        showToast('Kết nối CTI thành công', 'success');

        const ops = {
            extension: mipbxUserInfo.extension,
            connector_server: mipbxUserInfo.connector_server,
            api_key: mipbxUserInfo.api_key,
            api_domain: mipbxUserInfo.freshdesk_domain,
            freshdesk_user_id: mipbxUserInfo.freshdesk_id,
            freshdesk_user_name: mipbxUserInfo.freshdesk_name,
            queues_config: JSON.parse(mipbxUserInfo.queue_config)
        };

        socket.emit('userConnectv2', ops);

        await checkQueueStatus();
        await getStatusExtension();
    });

    socket.on('changeStatusAgent', function (data) {
        data = decodeDataFromSocket(data);
        console.log(data);
        setStatusAgent(data.value.status);
    });

    socket.on('callEvent', async function (data) {
        data = decodeDataFromSocket(data);
        console.log(data);

        if (
            data.value.extension === mipbxUserInfo.extension &&
            data.value.connector_server === mipbxUserInfo.connector_server
        ) {
            await setDataStorage('current-call', data);

            document.getElementById('cur-status-call').innerText = data.event;

            if (data.event === 'ringing') {
                setDurationAutoIncrement();
                document.getElementById('btn-ticket-box').classList.add('hidden');

                if (
                    data.value.calltype === 'InboundExtension' &&
                    mipbxUserInfo.device == 'webrtc'
                ) {
                    document.getElementById('btnAnswerCall').classList.remove('hidden');
                }

                setTimeInterval('0');
                document.getElementById('btnHangupCall').classList.remove('hidden');

                let checkTab = document.getElementById('btnTabCall');
                if (!checkTab.classList.contains('active-tab')) {
                    checkTab.click();
                }

                setScreenPopup(data);
                viewCurrentCall();

                client.interface.trigger("show", { id: "softphone" });
            }

            else if (data.event === 'answered') {
                setTimeInterval('0');
                document.getElementById('btnAnswerCall').classList.add('hidden');
                document.getElementById('btnHold').classList.remove('disabled-click');
                document.getElementById('btnMute').classList.remove('disabled-click');
            }

            else if (data.event === 'hangup') {
                setTimeInterval('null');
                clearInterval(intervalGlobalDuation);

                document.getElementById('btnHangupCall').classList.add('hidden');
                document.getElementById('btnAnswerCall').classList.add('hidden');
                document.getElementById('btnHold').classList.add('disabled-click');
                document.getElementById('btnMute').classList.add('disabled-click');
            }
        }
    });

    socket.on('ringing2', function (data) {
        data = decodeDataFromSocket(data);
        document.getElementById('cur-contact-name').innerText = data.value.contactName;
    });

    socket.on(`ticketBox${mipbxUserInfo.freshdesk_id}`, function (data) {
        data = decodeDataFromSocket(data);
        console.log(data);

        currentTicket = data.message;
        document.getElementById('btn-ticket-box').classList.remove('hidden');
    });

    socket.on('getStatusMember', function (data) {
        data = decodeDataFromSocket(data);
        console.log(data);
        renderHTMLQueues(data);
    });

    console.log('Socket listeners attached safely');
}

function parseDataResponse(data) {
    return JSON.parse(data.response);
}
// async function getDataStorage(key) {
//   try {
//     let data = await client.db.get(key);
//     return data;
//   } catch (errGetDataStorage) {
//     return null;
//   }
// }
// async function setDataStorage(key, options) {
//   try {
//     let defaultTTL = 60 * 60 * 12;
//     await client.db.set(key, options, { ttl: defaultTTL });

//     // 🔍 thêm 2 dòng này để debug
//     const check = await client.db.get(key);
//     console.log("📦 Đã lưu client.db:", key, check);
//     return true;
//   } catch (errSetDataStorage) {
//     // return false;
//   }
// }
// async function clearDataStorage(key) {
//   try {
//     await client.db.delete(key);
//     return true;
//   } catch (e) {
//     // return false;
//   }
// }
async function getDataStorage(key) {
    try {
        const raw = await localStorage.getItem(key);
        if (!raw) return null;
        return JSON.parse(raw);
    } catch (err) {
        console.error("getDataStorage error:", err);
        return null;
    }
}

async function setDataStorage(key, value) {
    try {
        await localStorage.setItem(key, JSON.stringify(value));
        console.log("📦 Đã lưu localStorage:", key, value);
        return true;
    } catch (err) {
        console.error("setDataStorage error:", err);
        return false;
    }
}

async function clearDataStorage(key) {
    try {
        await localStorage.removeItem(key);
        return true;
    } catch (err) {
        console.error("clearDataStorage error:", err);
        return false;
    }
}
async function clickToCall() {
    document.getElementById('msg-error').setAttribute('open', false);
    const phone = document.getElementById('input-phonenum').value;
    let check = await checkphonevalid(phone);
    if (check) {
        console.log('click to call', phone, did);
        if (mipbxUserInfo.device === 'webrtc') {
            if (did === null || did === undefined || did === '') {
                webRTC.invite(phone);
            } else {
                webRTC.invite(phone, { 'outbound-did': did });
            }

        } else {
            try {
                let options = {
                    context: {
                        "secret": mipbxUserInfo.secret,
                        "extension": mipbxUserInfo.extension,
                        "phone": phone,
                        "did": null
                    }
                };
                if (did !== null && did !== undefined && did !== '') {
                    options.context['did'] = did;
                }
                console.log('options click to call', options);
                let resClickToCall = await client.request.invokeTemplate('clickToCall', options);
                console.log(resClickToCall);
            } catch (errClickToCall) {
                console.log(errClickToCall);
            }
        }
    } else {
        document.getElementById('msg-error').innerText = "Notice!! Phone number invalid.";
        document.getElementById('msg-error').setAttribute('open', true);
        setTimeout(() => { document.getElementById('msg-error').setAttribute('open', false); }, 1000);
    }
}

async function getLoggedInUserData() {
    try {
        const data = await client.data.get("loggedInUser");
        // console.log(data);
        const {
            loggedInUser: { contact: { id, name, email } }
        } = data;
        console.log(id, name, email);
        // mipbxUserInfo.freshdesk_id = id;
        // mipbxUserInfo.freshdesk_name = name;
        // mipbxUserInfo.freshdesk_email = email;
        mipbxUserInfo = {
            freshdesk_id: id,
            freshdesk_name: name,
            freshdesk_email: email,
        }
        // console.log(mipbxUserInfo);
        return true;
        // success operation
        // "data" is {loggedInUser: {‘available’: “true”, ... }}
    } catch (error) {
        // return false;
        // failure operation
    }
}

async function getDomainName() {
    try {
        const data = await client.data.get("domainName");
        console.log(data);
        mipbxUserInfo.freshdesk_domain = 'https://' + data.domainName + '/';
        return true;
        // success operation
        // "data" is {loggedInUser: {‘available’: “true”, ... }}
    } catch (error) {
        // return false;
        // failure operation
    }
}
function renderHTMLVerifyKey() {
    document.getElementsByClassName('main')[0].classList.add('hidden');
    document.getElementsByTagName('call-verify')[0].innerHTML = `
    <div class="fw-widget-wrapper">
      <fw-input id="input-apikey" label="Your API Key" icon-left="freshconnect" warning-text="" error-text="Invalid user ID"
    placeholder="Enter your API Key" required clear-input value="" hint-text="API Key will be find in your setting profile">
    </div>
    <section>
      <fw-inline-message id="msg-apikey" open="false" type="error">This is an error alert message.</fw-inline-message>
      <br>
      <fw-button color="primary" id="btnAPIKey"> SAVE </fw-button>
      <fw-button color="secondary" id="btnLogoutAcc2"> LOGOUT </fw-button>
    </section>`;
    document.getElementById('btnAPIKey').addEventListener('click', updateAPIKey);
    document.getElementById('btnLogoutAcc2').addEventListener('click', logoutUser);
    document.getElementsByTagName('call-verify')[0].classList.remove('hidden');
    return true;
    // return `<div class="fw-widget-wrapper">
    //     <fw-input id="input-apikey" label="Your API Key" icon-left="freshconnect" warning-text="" error-text="Invalid user ID"
    //       placeholder="Enter your API Key" required clear-input value="">
    //   </div>`;
}
function decodeDataFromSocket(data) {
    return JSON.parse(decodeURIComponent(window.escape(window.atob(data))));
}

function renderHTMLQueues(data) {
    // document.getElementById('queue-list').innerHTML = '';
    const queues_config = JSON.parse(mipbxUserInfo.queue_config);
    const queues = mipbxUserInfo.queues.split(',');

    console.log(queues_config, queues);
    if (data === null) {
        for (let i = 0; i < queues.length; i++) {
            // 🔥 Nếu queue đã tồn tại thì skip
            if (document.getElementById(`parent-queue-${queues[i]}`)) {
                console.log('Queue đã tồn tại, bỏ qua:', queues[i]);
                continue;
            }
            // console.log(queues[i]);
            const newDiv = document.createElement("div");
            let queueName = '';
            if (queues_config !== null) {
                if (queues_config.hasOwnProperty(queues[i])) {
                    queueName = ' - ' + queues_config[queues[i]]
                } else {
                    queueName = queues[i];
                }
            } else {
                queueName = queues[i];
            }

            // let queueName = queues_config.hasOwnProperty(queues[i]) ? ' - ' + queues_config[queues[i]] : '';
            newDiv.classList.add(`col-xs-12`, `feature-item`, `feature-item-queue`, `item-queue-${queues[i]}`);

            newDiv.innerHTML =
                `<div id="parent-queue-${queues[i]}">
        <div class="txt-queue text-queues">
        <span class="title-queue-login">${queues[i]} ${queueName}</span>
        <a href="javascript:void(0);" id="btn-login-logout-${queues[i]}" data-queue="${queues[i]}" status-login="0" class="btn btn-xs pull-right"><b>[SIGN IN]</b></a>
      </div>
      <div class="loading-queues center hidden">
      <fw-spinner size="small"></fw-spinner>
      </div>
     `;
            document.getElementById('queue-list').prepend(newDiv);
            document.getElementById(`btn-login-logout-${queues[i]}`).addEventListener('click', loginQueue);
        }
    }
    else {

        if (queues.indexOf(data.queue) > -1) {
            console.log('OK');
            if (data.inqueue === "1") {
                const elementQ = document.getElementById(`btn-login-logout-${data.queue}`);
                elementQ.setAttribute('status-login', "1");
                elementQ.innerHTML = '<b>[SIGN OUT]</b>';
                if (data.paused === "0") {
                    const optionsQ = document.getElementById(`parent-queue-${data.queue}`);
                    console.log(optionsQ.childNodes);
                    // const newLoadingQueue = document.createElement("div");
                    // newLoadingQueue.classList.add('loading-queues','center','hidden');
                    // newLoadingQueue.innerHTML = `<fw-spinner size="small"></fw-spinner>`;
                    // optionsQ.appendChild(newLoadingQueue);
                    let childElement = optionsQ.querySelector(".option-queue");
                    let newOptionQueue = document.createElement("div");
                    newOptionQueue.classList.add('option-queue');
                    if (childElement) {
                        newOptionQueue = childElement;
                    }

                    newOptionQueue.innerHTML = `
                  <div class="">
                    <div class="col-xs-6 col-md-6 col-queue" id="btn-acw-${data.queue}" data-queue="${data.queue}">
                      <fw-button class="btn-queue" data-queue="${data.queue}" size="small" color="secondary">ACW</fw-button>
                    </div>
                    <div class="col-xs-6 col-md-6" id="btn-aux-${data.queue}" data-queue="${data.queue}">
                      <fw-popover id="popover-${data.queue}">
                        <fw-button id="btn-${data.queue}" class="btn-queue" data-queue="${data.queue}" size="small" slot="popover-trigger">AUX</fw-button>
                        <fw-list-options id="currency-${data.queue}" slot="popover-content"></fw-list-options>
                      </fw-popover>
                    </div>
        
                  </div>
                `;
                    const rupeeData = [
                        { value: 'MEETING', text: 'MEETING' },
                        { value: 'WC', text: 'WC' },
                        { value: 'LUNCH', text: 'LUNCH' },
                    ];

                    optionsQ.appendChild(newOptionQueue);
                    const currency = document.getElementById(`currency-${data.queue}`);
                    currency.options = rupeeData;
                    document.getElementById(`btn-acw-${data.queue}`).addEventListener('click', pauseACW);
                    document.getElementById(`btn-aux-${data.queue}`).addEventListener('click', pauseAUX);
                    document.getElementById(`btn-login-logout-${data.queue}`).addEventListener('click', loginQueue);
                    currency.addEventListener('fwChange', chooseAUX);
                } else {
                    const optionsQ = document.getElementById(`parent-queue-${data.queue}`);
                    let childElement = optionsQ.querySelector(".option-queue");
                    let newOptionQueue = document.createElement("div");
                    newOptionQueue.classList.add('option-queue');
                    if (childElement) {
                        newOptionQueue = childElement;
                    }
                    newOptionQueue.innerHTML = `
                  <div class="">
                    <div class="col-xs-6 col-md-6 col-queue" id="btn-resume-${data.queue}" data-queue="${data.queue}">
                      <fw-button class="btn-queue resume" data-queue="${data.queue}" size="small" color="secondary" >RESUMSE - ${data.reason}</fw-button>
                    </div>
                  </div>
                `;
                    optionsQ.appendChild(newOptionQueue);
                    document.getElementById(`btn-resume-${data.queue}`).addEventListener('click', resumeQueue);
                }

            } else {
                const elementQ = document.getElementById(`btn-login-logout-${data.queue}`);
                elementQ.setAttribute('status-login', "0");
                elementQ.innerHTML = '<b>[SIGN IN]</b>';
                // optionsQ.remove();
                // console.log(optionsQ);
            }

            // const optionsQ = document.getElementById(`parent-queue-${data.queue}`);
            // optionsQ.removeChild(optionsQ.lastChild)
            // const newOptionQueue = document.createElement("div");
            // newOptionQueue.classList.add('option-queue');


        }
    }
    // document.querySelectorA,ll('.div-keyboard .num').addEventListener('click',keypadClick(this));


}

function keypadClick() {
    let num = this.getAttribute('data');
    let curr = document.getElementById('input-phonenum').value;
    // document.getElementById('input-phonenum').text() = curr + "" + num;
    document.getElementById('input-phonenum').value = curr + "" + num;
    // if(curr!='') document.getElementById('clear-input').classList.remove('hidden');
}
function setStatusAgent(status) {
    document.getElementById('ext-status').classList.add('offline');
    document.getElementById('ext-status').classList.remove('online');
    document.getElementById('ext-status').classList.remove('busy');
    // document.getElementById('ext-text').innerText = '-UnAvailable';
    if (status.toLowerCase() === "unavailable") {
        selectedValue.innerHTML = '<i class="fa fa-circle fa-offline"></i> Offline';
        document.getElementById('ext-status').classList.add('offline');
        document.getElementById('ext-status').classList.remove('online');
        document.getElementById('ext-status').classList.remove('busy');
        // document.getElementById('ext-text').innerText = '-UnAvailable';
    }
    else if (status.toLowerCase() === 'not_inuse' || status.toLowerCase() === 'idle') {
        selectedValue.innerHTML = '<i class="fa fa-circle fa-online"></i> Online';
        document.getElementById('ext-status').classList.add('online');
        document.getElementById('ext-status').classList.remove('offline');
        document.getElementById('ext-status').classList.remove('busy');
        // document.getElementById('ext-text').innerText = '-Online';
    }
    else if (status.toLowerCase() === 'inuse' || status.toLowerCase() === 'ringing') {
        selectedValue.innerHTML = '<i class="fa fa-circle fa-red"></i> Busy';
        document.getElementById('ext-status').classList.add('busy');
        document.getElementById('ext-status').classList.remove('online');
        document.getElementById('ext-status').classList.remove('offline');
        // document.getElementById('ext-text').innerText = '-InUse';
    }
    // else {

    // }
}

// function setSelectTab() {
//   let tabs = document.getElementsByClassName('tab-child');
//   for (let i = 0; i < tabs.length; i++) {
//     (function (index) {
//       tabs[index].addEventListener("click", function () {
//         console.log("Clicked index: " + tabs[index]);
//         console.log(tabs[index].getAttribute('data-tab'));
//         let tb = tabs[index].getAttribute('data-tab');
//         if (tb === 'settings') {
//           document.getElementById('btnTabSetting').classList.add('active-tab');
//           document.getElementById('btnTabCall').classList.remove('active-tab');
//           document.getElementById(`tab-settings`).classList.remove('hidden');
//           document.getElementById(`tab-call`).classList.add('hidden');
//         } else {
//           document.getElementById('btnTabSetting').classList.remove('active-tab');
//           document.getElementById('btnTabCall').classList.add('active-tab');
//           document.getElementById(`tab-settings`).classList.add('hidden');
//           document.getElementById(`tab-call`).classList.remove('hidden');
//         }
//       })
//     })(i);
//   }
// }
function setKeyboard() {
    document.getElementById('btn-1').addEventListener('click', keypadClick);
    document.getElementById('btn-2').addEventListener('click', keypadClick);
    document.getElementById('btn-3').addEventListener('click', keypadClick);
    document.getElementById('btn-4').addEventListener('click', keypadClick);
    document.getElementById('btn-5').addEventListener('click', keypadClick);
    document.getElementById('btn-6').addEventListener('click', keypadClick);
    document.getElementById('btn-7').addEventListener('click', keypadClick);
    document.getElementById('btn-8').addEventListener('click', keypadClick);
    document.getElementById('btn-9').addEventListener('click', keypadClick);
    document.getElementById('btn-0').addEventListener('click', keypadClick);
    document.getElementById('btn-star').addEventListener('click', keypadClick);
    document.getElementById('btn-diff').addEventListener('click', keypadClick);
}

function checkphonevalid(phoneNum) {
    phoneNum = phoneNum.replace(/[^\d]/g, '');
    if (phoneNum.length > 6 && phoneNum.length < 11) { return phoneNum; }
    return false;
}

async function viewCurrentCall() {
    let curCall = await getDataStorage('current-call');
    if (curCall !== null) {
        document.getElementById('dial-pad').classList.add('hidden');
        document.getElementById('current-call').classList.remove('hidden');
        document.getElementById('btn-currentcall').classList.add('hidden');
        // document.getElementById('personal').classList.add('popupcall');
        document.getElementById('btn-back-dialpad').classList.remove('hidden');
        document.getElementById('btn-back-dialpad2').classList.remove('hidden');
        setScreenPopup(curCall);
    } else {
        document.getElementById('dial-pad').classList.add('hidden');
        document.getElementById('not-call').classList.remove('hidden');
        document.getElementById('btn-currentcall').classList.add('hidden');
        document.getElementById('btn-back-dialpad').classList.remove('hidden');
        document.getElementById('btn-back-dialpad2').classList.remove('hidden');
    }
    // if(!webRTC.cus.isCall){
    //   document.getElementById('btnHold').classList.add('hidden');
    //   document.getElementById('btnMute').classList.add('hidden');
    //   document.getElementById('btnKeypad').classList.add('hidden');

    //   document.getElementById('txt-hold').classList.add('hidden');
    //   document.getElementById('txt-mute').classList.add('hidden');
    //   document.getElementById('txt-keypad').classList.add('hidden');
    // }
}
function viewDialPad() {
    // document.getElementById('personal').classList.remove('popupcall');
    document.getElementById('dial-pad').classList.remove('hidden');
    document.getElementById('current-call').classList.add('hidden');
    document.getElementById('btn-currentcall').classList.remove('hidden');
    document.getElementById('not-call').classList.add('hidden');
    document.getElementById('btn-back-dialpad').classList.add('hidden');
    document.getElementById('btn-back-dialpad2').classList.add('hidden');
}
async function viewTicket() {
    if (currentTicket !== null) {
        client.interface.trigger("click", {
            id: "ticket",
            value: currentTicket
        });
    } else {
        try {
            let data = await client.interface.trigger("showNotify", {
                type: "warning",
                title: "Notice!!",
                message: "Notice!! Not found ticket"
                /* The "message" should be plain text */
            });
            console.log(data); // success message
        } catch (error) {
            // failure operation
            console.error(error);
        }
    }
}
function setScreenPopup(data) {
    document.getElementById('cur-type-call').setAttribute('value', data.value.calltype);
    if (data.value.calltype === 'InboundExtension') {
        document.getElementById('cur-contact-name').innerText = data.value.fromnumber;
        document.getElementById('cur-phone-num').innerText = data.value.fromnumber;
    } else {
        document.getElementById('cur-contact-name').innerText = data.value.tonumber;
        document.getElementById('cur-phone-num').innerText = data.value.tonumber;
    }
}
function setTimeInterval(time) {

    document.getElementById('call-duration').setAttribute('data-time', time);
    return true;
}
function setDurationAutoIncrement() {
    if (intervalGlobalDuation) {
        clearInterval(intervalGlobalDuation);
    }
    intervalGlobalDuation = setInterval(function () {
        let newSec = parseInt(document.getElementById('call-duration').getAttribute('data-time'));
        if (newSec >= 0) {
            newSec++;
            document.getElementById('call-duration').innerHTML = formatSecondToTimeHour(newSec);
            document.getElementById('call-duration').setAttribute('data-time', newSec);
        }
    }, 1000);
}
function hangupCall() {
    // if(webRTC.cus.isCall){
    //   webRTC.bye();
    // }else{
    //   webRTC.cancel();
    // }
    if (mipbxUserInfo.device == 'webrtc') {
        webRTC.terminate();
        clearInterval(intervalGlobalDuation);
        // setTimeInterval('null');
    }
}
function formatSecondToTimeHour(numSeconds) {
    // if(numSeconds == null) return '00:00:00';
    numSeconds = parseInt(numSeconds);
    if (numSeconds > 0) {
        let date = new Date(null);
        date.setSeconds(numSeconds); // specify value for SECONDS here
        return date.toISOString().substr(11, 8);
    }
}
async function pauseACW() {
    // console.log(this)
    actionTMP.reason = 'ACW';
    let queuetmp = this.getAttribute('data-queue');
    if (typeof queuetmp !== 'undefined') {
        actionTMP.queue = queuetmp;
        let params = {
            queue: queuetmp,
            extension: mipbxUserInfo.extension,
            agentId: mipbxUserInfo.agentid,
            secret: mipbxUserInfo.secret,
            pause: true,
            reason: actionTMP.reason
        }
        const options = { body: JSON.stringify(params) };
        document.querySelector(`#parent-queue-${actionTMP.queue} .loading-queues`).classList.remove('hidden');
        document.querySelector(`#parent-queue-${actionTMP.queue} .option-queue`).classList.add('hidden');
        try {
            const optionsQ = document.getElementById(`parent-queue-${actionTMP.queue}`);
            optionsQ.removeChild(optionsQ.lastChild)
            let resPauseACW = await client.request.invokeTemplate('pauseQueue', options);
            resPauseACW = await parseDataResponse(resPauseACW);
            console.log(resPauseACW);
            document.querySelector(`#parent-queue-${actionTMP.queue} .loading-queues`).classList.add('hidden');
        } catch (errPauseAUX) {
            // console.log(errPauseAUX);
            // document.querySelector(`#parent-queue-${actionTMP.queue} .loading-queues`).classList.add('hidden');
            // document.querySelector(`#parent-queue-${actionTMP.queue} .option-queue`).classList.remove('hidden');
        }
    }
    // console.log(actionTMP);

}
async function resumeQueue() {
    // console.log(this)
    actionTMP.reason = 'ACW';
    let queuetmp = this.getAttribute('data-queue');
    if (typeof queuetmp !== 'undefined') {
        actionTMP.queue = queuetmp;
        let params = {
            queue: queuetmp,
            extension: mipbxUserInfo.extension,
            agentId: mipbxUserInfo.agentid,
            secret: mipbxUserInfo.secret,
            pause: false,
            reason: ''
        }
        const options = { body: JSON.stringify(params) };
        console.log(params);
        document.querySelector(`#parent-queue-${actionTMP.queue} .loading-queues`).classList.remove('hidden');
        document.querySelector(`#parent-queue-${actionTMP.queue} .option-queue`).classList.add('hidden');
        try {
            const optionsQ = document.getElementById(`parent-queue-${actionTMP.queue}`);
            optionsQ.removeChild(optionsQ.lastChild)
            let resPauseAUX = await client.request.invokeTemplate('pauseQueue', options);
            resPauseAUX = await parseDataResponse(resPauseAUX);
            document.querySelector(`#parent-queue-${actionTMP.queue} .loading-queues`).classList.add('hidden');
            console.log(resPauseAUX);
        } catch (errPauseAUX) {
            // console.log(errPauseAUX);
            // document.querySelector(`#parent-queue-${actionTMP.queue} .loading-queues`).classList.add('hidden');
            // document.querySelector(`#parent-queue-${actionTMP.queue} .option-queue`).classList.remove('hidden');
        }
    }
}
function pauseAUX() {
    // console.log(this.getAttribute('data-queue'));
    let queuetmp = this.getAttribute('data-queue');
    if (typeof queuetmp !== 'undefined') {
        actionTMP.queue = queuetmp;
    }
}
async function chooseAUX() {
    actionTMP.reason = this.value;
    // document.querySelector(`#btn-aux-${actionTMP.queue} fw-popover .popper-content`);
    // console.log(document.querySelector(`#btn-aux-${actionTMP.queue} fw-popover .popper-content`));
    // document.getElementsByClassName('popper-content')[0].removeAttribute('data-show');
    document.getElementById(`popover-${actionTMP.queue}`).hide();
    let params = {
        queue: actionTMP.queue,
        extension: mipbxUserInfo.extension,
        agentId: mipbxUserInfo.agentid,
        secret: mipbxUserInfo.secret,
        pause: true,
        reason: actionTMP.reason
    }
    const options = { body: JSON.stringify(params) };
    console.log(params);
    document.querySelector(`#parent-queue-${actionTMP.queue} .loading-queues`).classList.remove('hidden');
    document.querySelector(`#parent-queue-${actionTMP.queue} .option-queue`).classList.add('hidden');
    try {
        const optionsQ = document.getElementById(`parent-queue-${actionTMP.queue}`);
        optionsQ.removeChild(optionsQ.lastChild)
        let resPauseAUX = await client.request.invokeTemplate('pauseQueue', options);
        resPauseAUX = await parseDataResponse(resPauseAUX);
        console.log(resPauseAUX);
        document.querySelector(`#parent-queue-${actionTMP.queue} .loading-queues`).classList.add('hidden');
    } catch (errPauseAUX) {
        // console.log(errPauseAUX);
        // document.querySelector(`#parent-queue-${actionTMP.queue} .loading-queues`).classList.add('hidden');
        // document.querySelector(`#parent-queue-${actionTMP.queue} .option-queue`).classList.remove('hidden');
    }


    // this.hide();
    // console.log(document.getElementById(`popover-${actionTMP.queue}`));
    // document.getElementById(`popover-${actionTMP.queue}`).removeAttribute('data-show');
}
async function loginQueue() {
    let queuetmp = this.getAttribute('data-queue');
    let status = this.getAttribute('status-login');
    // console.log(status);
    // if (typeof queuetmp != 'undefined') {
    actionTMP.queue = queuetmp;
    let params = {
        queue: actionTMP.queue,
        extension: mipbxUserInfo.extension,
        agentId: mipbxUserInfo.agentid,
        secret: mipbxUserInfo.secret
    }
    let templateType = status === '1' ? 'logoutQueue' : 'loginQueue';
    const options = { body: JSON.stringify(params) };
    const elementQ = document.getElementById(`btn-login-logout-${actionTMP.queue}`);
    const oldTemp = elementQ.innerHTML;
    elementQ.style.pointerEvents = 'none';
    elementQ.innerHTML = '<i class="fa fa-spin fa-spinner"></i>';

    try {
        if (templateType === 'logoutQueue') {
            const optionsQ = document.getElementById(`parent-queue-${actionTMP.queue}`);
            optionsQ.removeChild(optionsQ.lastChild)
        }
        let resLoginQueue = await client.request.invokeTemplate(templateType, options);
        resLoginQueue = await parseDataResponse(resLoginQueue);
        console.log('123', resLoginQueue);
        elementQ.style.pointerEvents = 'auto';
        if (resLoginQueue.code === 400) {
            elementQ.innerHTML = oldTemp;
            document.getElementById('msg-error-2').innerText = resLoginQueue.result.message;
            document.getElementById('msg-error-2').setAttribute('open', true);
            setTimeout(() => { document.getElementById('msg-error-2').setAttribute('open', false); }, 2000);
        } else {
            return true;
        }
    } catch (errLoginQueue) {
        // elementQ.style.pointerEvents = 'auto';
    }
    // }

}
async function checkQueueStatus() {
    let params = {
        secret: mipbxUserInfo.secret,
        queue: mipbxUserInfo.queues,
    };
    const options = { body: JSON.stringify(params) };
    let resStatusQueue = await client.request.invokeTemplate('queueStatus', options);
    console.log('checkQueueStatus', resStatusQueue);
}
function unregisterWebRTC() {
    webRTC.unregister();
    // webRTC.register()
}
async function registerWebRTC() {
    let data = await getDataStorage('rtcdata');
    console.log('webRTC status', webRTC.cus.status);
    if (window._sipUA) {
        console.log("SIP already initialized");
        return;
    }
    console.log('registerWebRTC mipbxUserInfo', mipbxUserInfo);
    if (data !== null) {
        let str = '';
        Object.keys(data).forEach((item) => {
            str += data[item];
        });
        let registerdata = DecodeDataLogin(str);
        // console.log(registerdata);
        setTimeout(() => {
            const dataRegister = {
                domain: registerdata.serverSip,
                proxy: registerdata.proxySip,
                port: registerdata.portSip,
                pass: registerdata.passwordSip,
                extension: registerdata.extensionSip,
            };
            webRTC.register(mipbxUserInfo.name, dataRegister);
        }, 500);
    }
}
async function setWebRTCData(data) {
    // console.log(DecodeDataLogin(data));
    const result = data.match(/.{1,30}/g) || [];
    let tmp = {}
    result.forEach((item, index) => {
        tmp[index] = item;
    });
    await setDataStorage('rtcdata', tmp);
    // console.log(tmp);
}
function DecodeDataLogin(encoded) {
    const decoded = atob(atob(atob(encoded)));
    const parts = decoded.split('b6aed9ab7cdf85432c321757b4d48153');

    const objectsSip = {
        serverSip: atob(parts[0]),
        portSip: atob(parts[1]),
        proxySip: atob(parts[2]),
        extensionSip: atob(parts[3]),
        passwordSip: atob(parts[4]),

        turnUrls: atob(parts[5]),
        turnUsername: atob(parts[6]),
        turnPassword: atob(parts[7]),
    };

    return objectsSip;
};

// function clearInput() {
//   document.getElementById('input-phonenum').innerText = '';
//   document.getElementById('clear-input').classList.add('hidden');
// }
// function selectTab(){
//   console.log(this)
// }
function muteCall() {
    if (webRTC.cus.isCall) {
        let classlist = document.getElementById('btnMute').children[0].classList;
        if (webRTC.cus.isMute) {
            webRTC.unmute();
            if (classlist.contains('fa-microphone-slash')) {
                document.getElementById('btnMute').children[0].classList.remove('fa-microphone-slash');
                document.getElementById('btnMute').children[0].classList.add('fa-microphone');
                document.getElementById('txt-mute').innerHTML = 'Mute';
            }
        } else {
            webRTC.mute();
            if (document.getElementById('btnMute').children[0].classList.contains('fa-microphone')) {
                document.getElementById('btnMute').children[0].classList.remove('fa-microphone');
                document.getElementById('btnMute').children[0].classList.add('fa-microphone-slash');
                document.getElementById('txt-mute').innerHTML = 'UnMute';
            }
            // document.getElementById('btnMute').children[0].classList.remove('fa-microphone-slash').add('fa-microphone');
        }
    }
}
function holdCall() {
    if (webRTC.cus.isCall) {
        let classlist = document.getElementById('btnHold').children[0].classList;
        if (webRTC.cus.isHold) {
            webRTC.unhold();
            if (classlist.contains('fa-play')) {
                document.getElementById('btnHold').children[0].classList.remove('fa-play');
                document.getElementById('btnHold').children[0].classList.add('fa-pause');
                document.getElementById('txt-hold').innerHTML = 'Hold';
            }
        } else {
            webRTC.hold();
            if (classlist.contains('fa-pause')) {
                document.getElementById('btnHold').children[0].classList.remove('fa-pause');
                document.getElementById('btnHold').children[0].classList.add('fa-play');
                document.getElementById('txt-hold').innerHTML = 'UnHold';
            }
        }
    }
}
// function acceptCall(){
//   webRTC.accept();
// }
function answerCall() {
    document.getElementById('btnAnswerCall').classList.add('hidden');
    webRTC.accept();
}

// function callbackTriggerDialer(event) {
//   let data = event.helper.getData();
//   console.log(data);
//   // let phone = data.number;
//   // webRTC.invite(phone);
//   // socket.emit('click2callInfo', { ticketId: currentTicket, contactId: data.id, phone: phone, extension: mipbxUserInfo.extension });
//   // client.interface.trigger("show", { id: "softphone" });
//   // console.log(currentTicket);
//   // let url = _baseAPIUrl + 'call/clicktocall?extension=' + extension + '&secret=' + secret + '&phone=' + data.number;
//   // if(currentTicket!=null){
//   //   url+=`&fdTicketId=${currentTicket}`;
//   // }
//   // // console.log(url);
//   // try {
//   //   client.request.get(url, {});
//   //   loadingModal('hide');
//   // } catch (e) {
//   //   loadingModal('hide');
//   //   debugError(error);
//   //   showMessageBox('warning', 'Có lỗi xảy ra. Vui lòng thử lại');
//   // }
//   // return true;
// }
function initReceiveData(event) {
    let data = event.helper.getData();
    currentTicket = data.sender.location === "ticket_top_navigation" ? data.message.value : null;
    return true;
}

function callback_message(state, mess) {
    if (mipbxUserInfo.device == 'webrtc' && webRTC.cus.extension !== null && webRTC.cus.extension == mipbxUserInfo.extension && mipbxUserInfo.extension !== null) {
        if (state === 'error') {
            // document.getElementById('msg-error').innerText = mess;
            // document.getElementById('msg-error').setAttribute('open', true);
            // let checkTab = document.getElementById('btnTabCall');
            // if (!checkTab.classList.contains('active-tab')) {
            //   checkTab.click();
            // }
            console.log('WebRTC error:', mess);
        } else {
            document.getElementById('msg-error').setAttribute('open', false);
        }
    }
}
function call_ringging() {
    setTimeInterval('0');
}
function eventWebRTC(event, data) {
    console.log('eventWebRTC', event, data);
    if (data.event === 'incomingcall') {
        document.getElementById('btn-ticket-box').classList.add('hidden');
        if (data.value.calltype === 'InboundExtension') {
            document.getElementById('btnAnswerCall').classList.remove('hidden');
        }
        document.getElementById('btnHangupCall').classList.remove('hidden');
        let checkTab = document.getElementById('btnTabCall');
        if (!checkTab.classList.contains('active-tab')) {
            checkTab.click();
        }
        setScreenPopup({ value: { calltype: 'InboundExtension', fromnumber: data.phone, tonumber: mipbxUserInfo.extension } });
        viewCurrentCall();
        client.interface.trigger("show", { id: "softphone" });
    }
}
function showToast(message, type = 'error', duration = 3000) {
    const container = document.getElementById('toast-container');

    const toast = document.createElement('div');
    toast.className = `toast ${type}`;
    toast.innerText = message;

    container.appendChild(toast);

    // Trigger animation
    setTimeout(() => {
        toast.classList.add('show');
    }, 10);

    // Auto remove
    setTimeout(() => {
        toast.classList.remove('show');
        setTimeout(() => {
            container.removeChild(toast);
        }, 300);
    }, duration);
}

function actionAllLogin(e) { actionAll(e, 'login'); }
function actionAllAcw(e) { actionAll(e, 'acw'); }
function actionAllResume(e) { actionAll(e, 'resume'); }
function actionAllLogout(e) { actionAll(e, 'logout'); }
function onReasonAllChange(e) { actionAll(e, 'aux'); }
function selectDID(e) {
    did = e.detail.value;
    console.log('Selected DID:', did);
}
async function initEvents() {

    removeEvents();

    document.getElementById('btn-click-to-call').addEventListener('click', clickToCall);
    document.getElementById('btnLogoutAcc').addEventListener('click', logoutUser);
    document.getElementById('btnLoginAll').addEventListener('click', actionAllLogin);
    document.getElementById('btnACWAll').addEventListener('click', actionAllAcw);
    document.getElementById('btnResumAll').addEventListener('click', actionAllResume);
    document.getElementById('btnLogoutAll').addEventListener('click', actionAllLogout);
    document.getElementById('btn-currentcall')?.addEventListener('click', viewCurrentCall);
    document.getElementById('btn-back-dialpad')?.addEventListener('click', viewDialPad);
    document.getElementById('btn-back-dialpad2')?.addEventListener('click', viewDialPad);
    document.getElementById('btn-ticket-box')?.addEventListener('click', viewTicket);
    document.getElementById('select-did')?.addEventListener('fwChange', selectDID);
    document.getElementById('reason-all')?.addEventListener('fwChange', onReasonAllChange);
    // await setDidSelect();
    if (mipbxUserInfo.list_did.length > 0) {
        setTimeout(() => {
            let result = mipbxUserInfo.list_did
            console.log('result', result);
            let iconVariant = document.getElementById('select-did');
            console.log('iconVariant', iconVariant);
            if (!iconVariant) return;
            if (!iconVariant.classList.contains('hydrated')) {
                console.log('wait for fwReady');
                iconVariant.options = result;
                iconVariant.addEventListener('fwReady', () => {
                    console.log('set options 1');
                    iconVariant.options = result;
                });
            } else {
                console.log('set options 2');
                iconVariant.options = result;
            }

            iconVariant.setSelectedOptions([
                {
                    value: result[0].value,
                    text: result[0].text
                },
            ]);
            did = result[0].value;

            // iconVariant.addEventListener('fwChange', (e) => {
            //   console.log(e.detail);
            // });

        }, 1000)
    }
}

function removeEvents() {
    document.getElementById('btn-click-to-call')?.removeEventListener('click', clickToCall);
    document.getElementById('btnLogoutAcc')?.removeEventListener('click', logoutUser);
    document.getElementById('btnLoginAll')?.removeEventListener('click', actionAllLogin);
    document.getElementById('btnACWAll')?.removeEventListener('click', actionAllAcw);
    document.getElementById('btnResumAll')?.removeEventListener('click', actionAllResume);
    document.getElementById('btnLogoutAll')?.removeEventListener('click', actionAllLogout);
    document.getElementById('btn-currentcall')?.addEventListener('click', viewCurrentCall);
    document.getElementById('btn-back-dialpad')?.addEventListener('click', viewDialPad);
    document.getElementById('btn-back-dialpad2')?.addEventListener('click', viewDialPad);
    document.getElementById('btn-ticket-box')?.addEventListener('click', viewTicket);
    document.getElementById('select-did')?.removeEventListener('fwChange', selectDID);
    document.getElementById('reason-all')?.removeEventListener('fwChange', onReasonAllChange);
    // iconVariant?.removeEventListener('fwChange', (e) => {
    //   console.log(e.detail);
    // });
    // iconVariant.options = [];
}

function handleTabClick(e) {
    const tab = e.currentTarget;
    const tb = tab.getAttribute('data-tab');

    if (tb === 'settings') {
        document.getElementById('btnTabSetting').classList.add('active-tab');
        document.getElementById('btnTabCall').classList.remove('active-tab');
        document.getElementById('tab-settings').classList.remove('hidden');
        document.getElementById('tab-call').classList.add('hidden');
    } else {
        document.getElementById('btnTabSetting').classList.remove('active-tab');
        document.getElementById('btnTabCall').classList.add('active-tab');
        document.getElementById('tab-settings').classList.add('hidden');
        document.getElementById('tab-call').classList.remove('hidden');
    }
}
function setSelectTab() {
    let tabs = document.getElementsByClassName('tab-child');

    for (let i = 0; i < tabs.length; i++) {
        tabs[i].addEventListener("click", handleTabClick);
    }
}

function removeSelectTab() {
    let tabs = document.getElementsByClassName('tab-child');

    for (let i = 0; i < tabs.length; i++) {
        tabs[i].removeEventListener("click", handleTabClick);
    }
}

async function setDidSelect() {

    await customElements.whenDefined('fw-select');

    const select = document.getElementById('select-did');
    if (!select) return;
    console.log('fw-select is defined');
    await select.componentOnReady();
    console.log('fw-select is ready');
    const result = mipbxUserInfo.list_did;
    select.options = [];
    select.options = result;

    select.setSelectedOptions([result[0]]);
}