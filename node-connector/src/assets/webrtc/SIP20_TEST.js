let HasVideoDevice = false;
let HasAudioDevice = false;
let HasSpeakerDevice = false;
let AudioinputDevices = [];
let VideoinputDevices = [];
let SpeakerDevices = [];
const BASE_URL = window.location.origin;
function DetectDevices() {
    try {
        navigator.mediaDevices.enumerateDevices().then(function (deviceInfos) {
            // deviceInfos will not have a populated lable unless to accept the permission
            // during getUserMedia. This normally happens at startup/setup
            // so from then on these devices will be with lables.
            HasVideoDevice = false;
            HasAudioDevice = false;
            HasSpeakerDevice = false; // Safari and Firefox don't have these
            AudioinputDevices = [];
            VideoinputDevices = [];
            SpeakerDevices = [];
            for (var i = 0; i < deviceInfos.length; ++i) {
                if (deviceInfos[i].kind === "audioinput") {
                    HasAudioDevice = true;
                    AudioinputDevices.push(deviceInfos[i]);
                }
                else if (deviceInfos[i].kind === "audiooutput") {
                    HasSpeakerDevice = true;
                    SpeakerDevices.push(deviceInfos[i]);
                }
                else if (deviceInfos[i].kind === "videoinput") {
                    HasVideoDevice = true;
                    VideoinputDevices.push(deviceInfos[i]);
                }
            }
            // console.log(AudioinputDevices, VideoinputDevices);
        }).catch(function (e) {
            console.error("Error enumerating devices", e);
        });
    }
    catch (err) {
        console.error("Error enumerating devices", err);
    }


}
DetectDevices();
// window.setInterval(function(){
window.setTimeout(function () {
    DetectDevices();
}, 5000);


var webRTC = {
    test: false,
    userAgent: false,
    config: {
        // authorizationUser: null,
        userAgentString: "CTI v2",
        autoStart: true,
        delegate: {
            onInvite: function (e) {
                console.log("invite");
                console.log(e);
                if (webRTC.cus.isCall) {
                    console.log("đang trong cuộc gọi");
                    e.terminate();
                    return false;
                }




                webRTC.session = e;
                webRTC.cus.isTransfer = false;
                webRTC.cus.isCall = true;
                webRTC.cus.calltype = "InboundExtension";
                webRTC.cus.phone = e.remoteIdentity.uri.normal.user;
                webRTC.cus.id = e.id.split("@")[0];
                webRTC.cus.callrefid = e.id.split("@")[0];
                webRTC.onCallback("invite");
                webRTC.audioAction("start", "in", "loop");
                eventWebRTC("incomingcall", { phone: webRTC.cus.phone });
                const btnAnswerCall = document.getElementById('btnAnswerCall');
                if (btnAnswerCall) {
                    btnAnswerCall.classList.remove('hidden');
                }

                // webRTC.onEvents(e);
                // Session Delegates
                webRTC.session.delegate = {
                    onBye: function (sip) { //kết thúc cuộc gọi đc accept
                        // alert("onBye updating..");
                        // return false;

                        console.log("delegate --------------onBye Incoming");
                        // onSessionRecievedBye(sip)

                        webRTC.cus.isCall = false;
                        // console.log("terminated");
                        // console.log(sip);  
                        webRTC.cus.status = 0;
                        webRTC.cus.statusText = "";
                        webRTC.onCallback("terminated");
                        webRTC.audioAction("stop");
                    },
                    onMessage: function (sip) {
                        alert("onMessage updating..");
                        return false;

                        console.log("delegate --------------onMessage Incoming");
                        // onSessionRecievedMessage(sip);
                    },
                    onInvite: function (sip) {
                        alert("onInvite updating..");
                        return false;

                        console.log("delegate --------------onInvite Incoming");
                        // onSessionReinvited(sip);
                    },
                    onSessionDescriptionHandler: function (sdh, provisional) {
                        // alert("onSessionDescriptionHandler updating..");
                        // return false;

                        console.log("delegate --------------onSessionDescriptionHandler Incoming");
                        // onSessionDescriptionHandlerCreated(sdh, provisional, false);

                        // console.log("accepted");  
                        // console.log(message);  
                        // console.log(cause); 

                        webRTC.cus.status = 2;
                        webRTC.cus.statusText = "Answered";
                        webRTC.onCallback("accepted");
                        webRTC.audioAction("stop");


                        //===================== accTrack
                        // Gets remote tracks
                        var session = webRTC.session;
                        // TODO: look at detecting video, so that UI switches to audio/video automatically.

                        var pc = session.sessionDescriptionHandler.peerConnection;
                        webRTC.test = pc;

                        var remoteAudioStream = new MediaStream();
                        // var remoteVideoStream = new MediaStream();


                        // console.log(sdh);
                        sdh.peerConnection.ontrack = function (event) {
                            console.log("ontrack000000000000000000000000");
                            pc.getTransceivers().forEach(function (transceiver) {
                                // console.log(111111111);
                                // Add Media
                                var receiver = transceiver.receiver;
                                if (receiver.track) {
                                    // console.log(22222222222222);
                                    if (receiver.track.kind == "audio") {
                                        // console.log(444444444444444);
                                        console.log("Adding Remote Audio Track");
                                        remoteAudioStream.addTrack(receiver.track);
                                    }
                                } else {
                                    // console.log(333333333333333);
                                }
                            });

                            // Attach Audio
                            // console.log(remoteAudioStream.getAudioTracks());
                            if (remoteAudioStream.getAudioTracks().length >= 1) {
                                // console.log("vào trạck");
                                webRTC.remoteVideo.srcObject = remoteAudioStream;
                                webRTC.remoteVideo.play();
                            }
                        }

                        // const remoteStream = new MediaStream();
                        // remoteStream.addTrack(receiver.track);
                        // webRTC.remoteVideo.srcObject = remoteStream;
                        // webRTC.remoteVideo.play();


                    },
                }
                // incomingInviteRequestDelegate
                webRTC.session.incomingInviteRequest.delegate = {
                    onCancel: function (sip) { //KH tự nhấn end trước khi nhấc máy



                        console.log("incomingInviteRequest --------------onCancel Incoming");
                        // onInviteCancel(sip)
                        webRTC.cus.isCall = false;
                        // console.log("terminated");
                        // console.log(sip);  
                        webRTC.cus.status = 0;
                        webRTC.cus.statusText = "";
                        webRTC.onCallback("terminated");
                        webRTC.audioAction("stop");
                    },
                }

                if (webRTC.cus.autoaccept == 1) {
                    setTimeout(function () {
                        e.accept();
                        $('.box-call-normal').removeClass("hide");
                        $('.box-call-rtc').addClass("hide");
                    }, 200)

                }
            },
        },

        authorizationPassword: null,
        // password: null,
        displayName: null,
        extension: null,
        uri: null,
        register: true,
        registerOptions: {
            expires: 300
        },
        transportOptions: {
            server: null,
            wsServers: null,
            traceSip: true,
            keepAliveInterval: 30
        },
        logLevel: "log",
        // builtinEnabled: true,
        // logConfiguration :true,
        // log: {
        //     builtinEnabled: true
        // },
        sessionDescriptionHandlerFactoryOptions: {
            constraints: {
                audio: true,
                video: false
            },
            alwaysAcquireMediaFirst: true,
            peerConnectionOptions: {
                rtcConfiguration: {
                    iceServers: []
                }
            }
        }
    },
    options: {
        sessionDescriptionHandlerOptions: {
            constraints: {
                audio: true,
                video: false
            },
            iceCheckingTimeout: 5000
        }
    },
    remoteVideo: document.createElement('video'),
    localVideo: document.createElement('video'),
    session: false,
    domain: "",
    cus: {
        isRegister: false,
        isCall: false,
        status: 0, //0 sẵn sàng, 1: ringing, 2: answered, 3: reject
        statusText: "",
        phone: "",
        extension: "",
        id: "",
        calltype: "",
        ticketid: "",
        callrefid: "", //id cua asterisk
        acceptCall: false,
        isHold: false,
        isMute: false,
        isTransfer: false,
        autoaccept: 0,
    },
    // audioIn: new Audio(BASE_URL + '/scripts/webrtc/sound/incoming.mp3'),
    // audioOut: new Audio(BASE_URL + '/scripts/webrtc/sound/outcoming.mp3'),
    // audioPress: new Audio(BASE_URL + '/scripts/webrtc/sound/press.mp3'),
    audioIn: new Audio('https://freshdesk-connector.t-plus.vn/webrtc/sound/incoming.mp3'),
    audioOut: new Audio('https://freshdesk-connector.t-plus.vn/webrtc/sound/outcoming.mp3'),
    audioPress: new Audio('https://freshdesk-connector.t-plus.vn/webrtc/sound/press.mp3'),
    audioAction: function (action = "start", type = "in", loop = false) {
        if (action == "start") {
            if (type == "in") {
                this.audioIn.play().then(function () {
                }).catch(function (e) {
                    console.log("Unable to play audio file.", e);
                    callback_message('error', "Unable to play audio");
                    // alert("Bạn đang có cuộc gọi đến, nhưng không thể phát âm thanh.");

                    // var title =webRTC.cus.phone;
                    // var option = {
                    //     'body' : 'Bạn đang có cuộc gọi đến, nhưng không thể phát âm thanh.',
                    //     'data' : {
                    //         'type' : 'accpectCall'
                    //     }
                    // }
                    // checkNotification(title,option,3000);
                    // setTimeout(checkNotification(title,option,7000),4000)
                });
                if (loop == 'loop') {
                    this.audioIn.addEventListener('ended', function () {
                        this.currentTime = 0;
                        this.play();
                    }, false);
                } else {
                    this.audioIn.addEventListener('ended', function () {
                        this.currentTime = 0;
                        this.pause();
                    }, false);
                }
            } else {
                this.audioOut.play().then(function () {
                }).catch(function (e) {
                    callback_message('error', "Unable to play audio");
                    // alert("Bạn đang có cuộc gọi đến, nhưng không thể phát âm thanh.");

                    // var title =webRTC.cus.phone;
                    // var option = {
                    //     'body' : 'Bạn đang có cuộc gọi đến, nhưng không thể phát âm thanh.',
                    //     'data' : {
                    //         'type' : 'accpectCall'
                    //     }
                    // }
                    // checkNotification(title,option,3000);
                    // setTimeout(checkNotification(title,option,7000),4000)
                });
                if (loop == 'loop') {
                    this.audioOut.addEventListener('ended', function () {
                        this.currentTime = 0;
                        this.play();
                    }, false);
                } else {
                    this.audioOut.addEventListener('ended', function () {
                        this.currentTime = 0;
                        this.pause();
                    }, false);
                }
            }
        } else {
            this.audioIn.pause();
            this.audioIn.currentTime = 0;

            this.audioOut.pause();
            this.audioOut.currentTime = 0;
        }

    },
    resetData: function () {
        webRTC.cus.isCall = false;
        webRTC.cus.status = 0;
        webRTC.cus.statusText = "";
        webRTC.cus.phone = "";
        // webRTC.cus.extension = "";	    
        webRTC.cus.id = "";
        webRTC.cus.calltype = "";
        webRTC.cus.ticketid = "";
        webRTC.cus.callrefid = "";
        webRTC.cus.acceptCall = false;
        webRTC.cus.isHold = false;
        webRTC.cus.isMute = false;
        webRTC.cus.isTransfer = false;
    },
    dtmf: function (number) {
        webRTC.audioPress.play()
            .then(function () { })
            .catch(function (e) {
                console.log("Unable to play audioPress.", e);
            });
        var options = {
            duration: 100,
            interToneGap: 70
        }
        var result = webRTC.session.sessionDescriptionHandler.sendDtmf(number.toString(), options);
        if (result) {
            console.log("Sent DTMF (" + number + ")");
            // webPhone.number_dtmf = '';
        }
        else {
            console.log("Failed to send DTMF (" + number + ")");
        }
    },
    invite: function (phone, options = {}) {
        if (!this.checkRegister()) {
            return false;
        }

        if (webRTC.cus.isCall) {
            console.log('Bạn đang trong cuộc gọ', '12321321312321312');
            // $.notify("Bạn đang trong cuộc gọi !.", "error");
            // $("#call").removeClass('active').attr('onclick','Calling(this)').find('i.fa-spinner').remove();
            return false;
        }

        var spdOptions = {
            earlyMedia: true,
            sessionDescriptionHandlerOptions: {
                iceGatheringTimeout: 500,
                constraints: {
                    audio: { deviceId: "default" },
                    video: false
                }
            }
        }
        if(typeof options['outbound-did'] !== 'undefined'){
            spdOptions.extraHeaders = ["outbound-did:"+options['outbound-did']];
            console.log('set outbound-did',options);
        }
        spdOptions.sessionDescriptionHandlerOptions.constraints.audio.autoGainControl = 1;
        spdOptions.sessionDescriptionHandlerOptions.constraints.audio.echoCancellation = 1;
        spdOptions.sessionDescriptionHandlerOptions.constraints.audio.noiseSuppression = 1;

        var targetURI = SIP.UserAgent.makeURI("sip:" + phone + "@" + webRTC.config.domain);
        webRTC.session = new SIP.Inviter(webRTC.UserAgent, targetURI, spdOptions);

        var inviterOptions = {
            requestDelegate: { // OutgoingRequestDelegate
                onTrying: function (sip) {
                    console.log("---------onTrying");
                    console.log(sip);
                    // onInviteTrying(sip);
                    if (sip.message.statusCode == 180 || sip.message.reasonPhrase == "Ringing" ||
                        sip.message.statusCode == 183 || sip.message.reasonPhrase == "Session Progress") {

                        webRTC.cus.isCall = true;
                        webRTC.cus.isTransfer = false;
                        webRTC.cus.status = 1;
                        webRTC.cus.statusText = "Ringing";
                        webRTC.cus.id = sip.message.callId;
                        webRTC.cus.callrefid = sip.message.callId;
                        webRTC.cus.calltype = "OutboundExtension";
                        webRTC.cus.phone = phone;

                        webRTC.onCallback("progress");

                        if (phone.length < 7) webRTC.audioAction("start", "out", "loop");
                    }
                },
                onProgress: function (sip) {
                    console.log("---------onProgress =======>");
                    //180 : gọi nội bộ
                    //183: gọi ra ngoài;
                    console.log(sip);
                    if (sip.message.statusCode == 180 || sip.message.reasonPhrase == "Ringing" ||
                        sip.message.statusCode == 183 || sip.message.reasonPhrase == "Session Progress") {

                        webRTC.cus.isCall = true;
                        webRTC.cus.isTransfer = false;
                        webRTC.cus.status = 1;
                        webRTC.cus.statusText = "Ringing";
                        webRTC.cus.id = sip.message.callId;
                        webRTC.cus.callrefid = sip.message.callId;
                        webRTC.cus.calltype = "OutboundExtension";
                        webRTC.cus.phone = phone;

                        webRTC.onCallback("progress");

                        if (phone.length < 7) webRTC.audioAction("start", "out", "loop");
                    }
                },
                onRedirect: function (sip) {
                    console.log("---------onRedirect =======>");
                    // onInviteRedirected(sip);
                },
                onAccept: function (sip) {
                    console.log("---------onAccept =======>");
                    console.log(sip);
                    // onInviteAccepted(false, sip);

                    //==========================
                    /*
                        Trường hợp gọi hotline k vào đc event onProgress (webRTC.cus.isCall = false)
                        nên cần check chỗ này để chuyển sang màn hình và set Answer
                    */
                    if (webRTC.cus.isCall == false) {
                        console.log("vao day ----------------- false")
                        webRTC.cus.isCall = true;
                        webRTC.cus.isTransfer = false;
                        webRTC.cus.status = 1;
                        webRTC.cus.statusText = "Ringing";
                        webRTC.cus.id = sip.message.callId;
                        webRTC.cus.callrefid = sip.message.callId;
                        webRTC.cus.calltype = "OutboundExtension";
                        webRTC.cus.phone = phone;
                        webRTC.onCallback("progress");
                        changeStatusAgent('ringing');

                        setTimeout(function () {
                            webRTC.cus.status = 2;
                            webRTC.cus.statusText = "Answered";
                            webRTC.onCallback("accepted");
                            webRTC.audioAction("stop");
                            changeStatusAgent('answered');
                        }, 1000)

                    } else {
                        webRTC.cus.status = 2;
                        webRTC.cus.statusText = "Answered";
                        webRTC.onCallback("accepted");
                        webRTC.audioAction("stop");
                    }
                    //end=======================


                },
                onReject: function (sip) {
                    console.log("---------onReject");
                    // console.log(sip);                    
                    // $.notify(sip.message.statusCode + ": " + sip.message.reasonPhrase, "error");

                    webRTC.cus.isCall = false;
                    webRTC.cus.status = 0;
                    webRTC.cus.statusText = "";
                    webRTC.onCallback("terminated");
                    webRTC.audioAction("stop");
                }
            }
        }

        webRTC.session.delegate = {
            onBye: function (sip) {
                console.log("---------onBye");

                changeStatusAgent('hangup'); //dùng trong trường hợp callhotline

                webRTC.cus.isCall = false;
                webRTC.cus.status = 0;
                webRTC.cus.statusText = "";
                webRTC.onCallback("terminated");
                webRTC.audioAction("stop");
                // onSessionRecievedBye(sip);

                webRTC.resetData();
            },
            onMessage: function (sip) {
                console.log("---------onMessage");
                // onSessionRecievedMessage(lineObj, sip);
            },
            onInvite: function (sip) {
                console.log("---------onInvite");
                // onSessionReinvited(lineObj, sip);
            },
            onSessionDescriptionHandler: function (sdh, provisional) {
                console.log("---------onSessionDescriptionHandler =======>");
                // console.log(sdh);


                //===================== accTrack
                // Gets remote tracks
                var session = webRTC.session;
                // TODO: look at detecting video, so that UI switches to audio/video automatically.

                var pc = session.sessionDescriptionHandler.peerConnection;
                webRTC.test = pc;

                var remoteAudioStream = new MediaStream();
                // var remoteVideoStream = new MediaStream();


                // console.log(sdh);
                sdh.peerConnection.ontrack = function (event) {
                    pc.getTransceivers().forEach(function (transceiver) {
                        // Add Media
                        var receiver = transceiver.receiver;
                        if (receiver.track) {
                            if (receiver.track.kind == "audio") {
                                console.log("Adding Remote Audio Track");
                                remoteAudioStream.addTrack(receiver.track);
                            }
                        }
                    });

                    // Attach Audio
                    // console.log(remoteAudioStream.getAudioTracks());
                    if (remoteAudioStream.getAudioTracks().length >= 1) {
                        // console.log("vào trạck");
                        webRTC.remoteVideo.srcObject = remoteAudioStream;
                        webRTC.remoteVideo.play();
                    }
                }
            }
        }
        webRTC.session.invite(inviterOptions).catch(function (e) {
            console.log("Failed to send INVITE:", e);
        });

        if (typeof options !== 'undefined' && options['type'] == 'click2call') {
            webRTC.onCallback("click2call", options);
        }
    },
    unregister_bk() { //====> done
        webRTC.cus.isRegister = false;
        webRTC.UserAgent.registerer.unregister();
        webRTC.UserAgent.transport.disconnect();
        webRTC.UserAgent.stop();
        if (webRTC.session)
            webRTC.session.bye().catch(function (error) {
                console.log("Could not BYE:", error);
            });
    },
    unregister: async function () {

        if (!webRTC.UserAgent || !webRTC.UserAgent.registerer) {
            return;
        }

        try {

            // 1️⃣ Remove listener TRƯỚC
            webRTC.UserAgent.registerer.stateChange.removeAllListeners();

            // 2️⃣ Unregister và chờ server phản hồi
            await webRTC.UserAgent.registerer.unregister();

            // 3️⃣ Dispose registerer
            webRTC.UserAgent.registerer.dispose();

        } catch (e) {
            console.log("Unregister error:", e);
        }

        try {
            await webRTC.UserAgent.stop();
        } catch (e) { }

        webRTC.cus.isRegister = false;

        if (webRTC.session) {
            webRTC.session.bye().catch(function (error) {
                console.log("Could not BYE:", error);
            });
            webRTC.session = null;
        }

        webRTC.UserAgent = null; // 🔥 rất quan trọng
    },
    register: function (name, data, callback) {  //===> done
        // data = decodeDataJson(data);
        // register_callback('is register 22222222222222222');
        console.log("register===========================");
        // console.log(data);

        //======================= 
        webRTC.config.userAgentString = "[CTI - Sip/0.20] - " + navigator.userAgent;
        webRTC.config.domain = data.domain;
        webRTC.config.authorizationPassword = data.pass;
        webRTC.config.displayName = data.extension;
        webRTC.config.contactName = data.extension;
        webRTC.config.extension = data.extension;
        webRTC.config.uri = SIP.UserAgent.makeURI('sip:' + data.extension + '@' + data.domain);
        webRTC.config.transportOptions.server = 'wss://' + data.proxy + ':' + data.port + '/ws';
        webRTC.config.logLevel = "warn"; //"error, warn, log, debug"


        webRTC.cus.autoaccept = data.autoaccept; //auto answer

        setTimeout(function () {
            if (!data.proxy || !data.domain) {
                // $.notify("Please check WebRTC information","error");
            }
        }, 2000)
        //=========================
        console.log(webRTC.config);
        if (webRTC.config.transportOptions?.wsServers !== undefined) {
            delete webRTC.config.transportOptions.wsServers;
        }
        webRTC.UserAgent = new SIP.UserAgent(webRTC.config);

        webRTC.UserAgent.registrationCompleted = false;
        webRTC.UserAgent.transport.ReconnectionAttempts = 99;

        webRTC.UserAgent.transport.onConnect = function () {
            console.log("webRTC.userAgent.transport.onConnect");
            // onTransportConnected();
            var RegistererRegisterOptions = {
                requestDelegate: {
                    onReject: function (sip) {
                        // console.log("onReject-----------")
                        console.log(sip.message.reasonPhrase, sip.message.statusCode)
                        // console.log(sip)
                        // onRegisterFailed(sip.message.reasonPhrase, sip.message.statusCode);
                    }
                }
            }
            // console.log("Sending Registration...");
            webRTC.UserAgent.registerer.register(RegistererRegisterOptions);
        }

        webRTC.UserAgent.transport.onDisconnect = function (error) {
            if (error) {
                console.log("Transport disconnect error");
                // onTransportConnectError(error);
            }
            else {
                console.log("Transport disconnect success");
                // onTransportDisconnected();
            }
        }

        // console.log(webRTC.UserAgent)
        webRTC.UserAgent.registerer = new SIP.Registerer(webRTC.UserAgent, { expires: 300 });
        // console.log("Creating Registerer... Done");


        webRTC.UserAgent.registerer.stateChange.addListener(function (newState) {
            console.log(webRTC.config.extension, "Registerer state changed to: ", newState);
            var xhr = new XMLHttpRequest();
            xhr.timeout = 1000;
            xhr.open("GET", "https://api.ipify.org?format=json", true);
            xhr.onreadystatechange = function () {
                if (xhr.readyState === 4 && xhr.status === 200) {
                    var res = JSON.parse(xhr.responseText);
                    console.log("Client IP:", res.ip);
                }
            };
            xhr.send();
            switch (newState) {
                case SIP.RegistererState.Initial:
                    console.log("WebRTC status: %c" + newState, "color: #15bde9;font-family: system-ui;font-size: 12px;font-weight:bold");
                    callback_message('success', "WebRTC status: " + newState);
                    break;
                case SIP.RegistererState.Registered:
                    webRTC.cus.isRegister = true;
                    webRTC.cus.extension = webRTC.config.extension;
                    console.log("WebRTC status: %c" + newState, "color: #1f8f1f;font-family: system-ui;font-size: 12px;font-weight:bold");
                    callback_message('success', "WebRTC status: " + newState);
                    break;
                case SIP.RegistererState.Unregistered:
                    webRTC.cus.isRegister = false;
                    console.log("WebRTC status: %c" + newState, "color: #c90000;font-family: system-ui;font-size: 12px;font-weight:bold");
                    callback_message('error', "WebRTC status: " + newState);
                    break;
                case SIP.RegistererState.Terminated:
                    console.log('error', "WebRTC status: " + newState);
                    break;
                default:
                    // alert("WebRTC status: "+newState);
                    callback_message('error', "WebRTC status: " + newState);
                    // console.log("WebRTC status: "+newState);
                    break;
            }
        });


        //đã set auto start nên k cần start ở đây
        // console.log("User Agent Connecting to WebSocket...");
        // webRTC.UserAgent.start().catch(function(error){ 
        //     console.log("webRTC.userAgent.start()");
        //     console.log(error);
        //     // onTransportConnectError(error);
        // });

    },
    refer: function (phone, callback) {
        var transferOptions = {
            requestDelegate: {
                onAccept: function (sip) {
                    console.log("Blind transfer Accepted");
                    webRTC.session.bye().catch(function (error) {
                        console.log("Could not BYE after blind transfer:", error);
                    });
                    webRTC.cus.isTransfer = true;
                    webRTC.cus.isCall = false;
                    webRTC.cus.status = 0;
                    webRTC.cus.statusText = "";
                    webRTC.onCallback("terminated");
                    webRTC.audioAction("stop");
                    // teardownSession();
                },
                onReject: function (sip) {
                    console.log("REFER rejected:", sip);
                }
            }
        }
        console.log("REFER - BLIND TRANSFER: ", phone + "@" + webRTC.config.domain);
        var referTo = SIP.UserAgent.makeURI("sip:" + phone + "@" + webRTC.config.domain);
        // console.log(referTo);
        webRTC.session.refer(referTo, transferOptions).catch(function (error) {
            console.log("Failed to REFER", error);
        });
        callback();
    },
    accept: function () {
        clearTimeout(webRTC.cus.acceptCall);
        webRTC.cus.acceptCall = setTimeout(function () {
            // console.log("Bạn đang nhấp Accpet call-----------------------");
            webRTC.session.accept();
        }, 200)

    },
    cancel: function () {
        webRTC.session.cancel();
    },
    reject: function () {
        webRTC.session.reject();
    },
    terminate: function () {
        switch (webRTC.cus.status) {
            case 1: //đang callout ringging
                console.log("Cancel call");
                webRTC.session.cancel();
                break;
            case 2: //đang answer
                console.log("Hangup call");
                webRTC.session.bye();
                break;
            default:
                console.log("Reject call");
                webRTC.session.reject();
                break;
        }

        webRTC.cus.isCall = false;
        webRTC.cus.status = 0;
        webRTC.cus.statusText = "";
        webRTC.onCallback("terminated");
        webRTC.audioAction("stop");
    },
    bye: function () {
        webRTC.session.bye();
    },
    hold: function (callback) {
        var sessionDescriptionHandlerOptions = webRTC.session.sessionDescriptionHandlerOptionsReInvite;
        sessionDescriptionHandlerOptions.hold = true;
        webRTC.session.sessionDescriptionHandlerOptionsReInvite = sessionDescriptionHandlerOptions;

        var options = {
            requestDelegate: {
                onAccept: function () {
                    if (webRTC.session && webRTC.session.sessionDescriptionHandler && webRTC.session.sessionDescriptionHandler.peerConnection) {
                        var pc = webRTC.session.sessionDescriptionHandler.peerConnection;
                        pc.getReceivers().forEach((RTCRtpReceiver) => {
                            if (RTCRtpReceiver.track) RTCRtpReceiver.track.enabled = false;
                        });
                        pc.getSenders().forEach((RTCRtpSender) => {
                            if (RTCRtpSender.track) RTCRtpSender.track.enabled = false;
                        });
                    }
                    webRTC.cus.isHold = true;
                },
                onReject: function () {
                    webRTC.cus.isHoldd = false;
                    console.log("Failed to put the call on hold");
                }
            }
        };
        webRTC.session.invite(options).catch(function (error) {
            webRTC.cus.isHold = false;
            console.log("Error attempting to take to call off hold", error);
        });
        // console.log(document.getElementById('btnHold').children());
        // callback();
    },
    unhold: function (callback) {
        var sessionDescriptionHandlerOptions = webRTC.session.sessionDescriptionHandlerOptionsReInvite;
        sessionDescriptionHandlerOptions.hold = false;
        webRTC.session.sessionDescriptionHandlerOptionsReInvite = sessionDescriptionHandlerOptions;

        var options = {
            requestDelegate: {
                onAccept: function () {
                    if (webRTC.session && webRTC.session.sessionDescriptionHandler && webRTC.session.sessionDescriptionHandler.peerConnection) {
                        var pc = webRTC.session.sessionDescriptionHandler.peerConnection;
                        pc.getReceivers().forEach((RTCRtpReceiver) => {
                            if (RTCRtpReceiver.track) RTCRtpReceiver.track.enabled = true;
                        });
                        pc.getSenders().forEach((RTCRtpSender) => {
                            if (RTCRtpSender.track) RTCRtpSender.track.enabled = true;
                        });
                    }
                    webRTC.cus.isHold = false;
                },
                onReject: function () {
                    webRTC.cus.isHoldd = true;
                    console.log("Failed to put the call on hold");
                }
            }
        };
        webRTC.session.invite(options).catch(function (error) {
            webRTC.cus.isHold = true;
            console.log("Error attempting to take to call off hold", error);
        });
        // callback();
    },
    mute: function (callback) {
        var pc = webRTC.session.sessionDescriptionHandler.peerConnection;
        pc.getSenders().forEach(function (RTCRtpSender) {
            if (RTCRtpSender.track.kind == "audio") {
                if (RTCRtpSender.track.IsMixedTrack == true) {
                    if (webRTC.session.data.AudioSourceTrack && webRTC.session.data.AudioSourceTrack.kind == "audio") {
                        console.log("Muting Audio");
                        webRTC.session.data.AudioSourceTrack.enabled = false;
                    }
                }
                else {
                    console.log("Muting Audio Track : " + RTCRtpSender.track.label);
                    RTCRtpSender.track.enabled = false;
                }
            }
        });
        webRTC.cus.isMute = true;
        // callback();  
    },
    unmute: function (callback) {
        var pc = webRTC.session.sessionDescriptionHandler.peerConnection;
        pc.getSenders().forEach(function (RTCRtpSender) {
            console.log(RTCRtpSender);
            if (RTCRtpSender.track.kind == "audio") {
                if (RTCRtpSender.track.IsMixedTrack == true) {
                    if (webRTC.session.data.AudioSourceTrack && webRTC.session.data.AudioSourceTrack.kind == "audio") {
                        console.log("Unmuting Audio");
                        webRTC.session.data.AudioSourceTrack.enabled = true;
                    }
                }
                else {
                    console.log("Unmuting Audio Track : " + RTCRtpSender.track.label);
                    RTCRtpSender.track.enabled = true;
                }
            }
        });

        webRTC.cus.isMute = false;
        // callback();   
    },
    checkRegister() {
        if (webRTC.cus.isRegister == false) {
            // alert("WebRTC Registration failed.");
            callback_message('error', "WebRTC Registration failed.");
            $("#call").removeClass('active').attr('onclick', 'Calling(this)').find('i.fa-spinner').remove();
            return false;
        }
        return true;
    },

    onEvents: function (event) {
        console.log("call event onEvents");
        //stream cuộc gọi
        // event.on('trackAdded', function() { 
        //     console.log("trackAdded");          
        //     event.sessionDescriptionHandler.peerConnection.getReceivers().forEach((receiver) => {
        //         if (receiver.track) {
        //             const remoteStream = new MediaStream();
        //             remoteStream.addTrack(receiver.track);
        //             webRTC.remoteVideo.srcObject = remoteStream;
        //             webRTC.remoteVideo.play();
        //         }
        //     })
        //     event.sessionDescriptionHandler.peerConnection.getSenders().forEach((sender) => {
        //         if (sender.track) {
        //             const localStream = new MediaStream();
        //             localStream.addTrack(sender.track);
        //             webRTC.localVideo.srcObject = localStream;
        //             // webRTC.localVideo.stop();
        //         }
        //     })
        // });

        // //co cuoc goi toi
        // event.on('invite', function(e){
        //     console.log("invite");
        //     console.log(e);
        //     if(webRTC.cus.isCall){
        //         console.log("đang trong cuộc gọi");
        //         e.terminate();
        //         return false;
        //     }
        //     webRTC.session = e;         
        //     webRTC.onEvents(e);

        //     //chấp nhận cuộc gọi
        //     // webRTC.accept();

        //     webRTC.cus.isCall    = true;
        //     webRTC.cus.calltype  = "InboundExtension";
        //     webRTC.cus.phone     = e.remoteIdentity.uri.normal.user;
        //     webRTC.cus.id        = e.id.split("@")[0];
        //     webRTC.cus.callrefid = e.id.split("@")[0];
        //     webRTC.onCallback("invite");

        //     webRTC.audioAction("start","in","loop");
        // });
        // event.on('reinvite', function(e){
        //     console.log("reinvite");
        //     console.log(e.status); 
        //     // console.log(e);
        // });

        // //Đang chờ
        // event.on('progress', function(message, cause) {
        //     console.log("progress");  

        //     // console.log(message);  
        //     // console.log(cause); 

        //     //180 : gọi nội bộ
        //     //183: gọi ra ngoài;
        //     if(message.statusCode == 180 || message.reasonPhrase == "Ringing" || 
        //         message.statusCode == 183 || message.reasonPhrase == "Session Progress"){
        //         console.log("vao day"); 
        //         console.log(message); 

        //         webRTC.cus.status = 1;
        //         webRTC.cus.statusText = "Ringing";
        //         webRTC.cus.id        = message.callId;
        //         webRTC.cus.callrefid = message.callId;

        //         webRTC.onCallback("progress");

        //         webRTC.audioAction("start","out","loop");
        //     } 
        // });


        // //Chấp nhận cuộc gọi [accepted + bye]
        // event.on('accepted', function(message, cause) {     
        //     console.log("accepted");  
        //     // console.log(message);  
        //     // console.log(cause); 

        //     webRTC.cus.status = 2;
        //     webRTC.cus.statusText = "Answered"; 
        //     webRTC.onCallback("accepted"); 

        //     webRTC.audioAction("stop"); 
        // });
        // event.on('bye', function(message, cause) {  
        //     webRTC.cus.isCall = false;
        //     console.log("bye");
        //     console.log(message);  
        //     console.log(cause); 
        //     webRTC.cus.status = 5;
        //     webRTC.cus.statusText = "Bye";
        //     webRTC.audioAction("stop"); 
        // });
        // //Từ chối cuộc gọi [rejected + failed]    
        // event.on('rejected', function(message, cause) {             
        //     console.log("rejected");
        //     console.log(message);  
        //     console.log(cause); 
        //     if(cause == "Busy"){
        //         $.notify(message.statusCode + ": " + message.reasonPhrase + "("+cause+")", "error");
        //     }
        //     webRTC.cus.status = 3;
        //     webRTC.cus.statusText = "Rejected";
        //     webRTC.audioAction("stop");  
        // }); 
        // event.on('failed', function (message, cause) {
        //     webRTC.cus.isCall = false;
        //     console.log("failed");
        //     console.log(message);  
        //     console.log(cause); 
        //     webRTC.cus.status = 4;
        //     webRTC.cus.statusText = "Failed";
        //     webRTC.audioAction("stop"); 
        //     if(typeof message!== 'undefined' && message.method == "INVITE" && message.statusCode == 500)
        //         $.notify(message.statusCode + ": " + message.reasonPhrase + "("+cause+")", "error");
        // });
        // event.on('terminated', function(message, cause) {   
        //     webRTC.cus.isCall = false;
        //     console.log("terminated");
        //     console.log(message);  
        //     console.log(cause); 
        //     webRTC.cus.status = 0;
        //     webRTC.cus.statusText = "";
        //     webRTC.onCallback("terminated");
        //     webRTC.audioAction("stop"); 

        // });     
        // event.on('cancel', function() {  //chưa dùng
        //     webRTC.cus.isCall = false;
        //     console.log("cancel");
        //     webRTC.audioAction("stop"); 
        // });
        // event.on('referRequested', function(message, cause) {    //chưa dùng
        //     console.log("referRequested");
        // });
        // event.on('replaced', function(message, cause) {  //chưa dùng
        //     console.log("replaced");
        // });
        // event.on('dtmf', function(message, cause) {  //chưa dùng
        //     console.log("dtmf");
        // });
        // event.on('SessionDescriptionHandler-created', function(message, cause) {   //chưa dùng  
        //     console.log("SessionDescriptionHandler-created");
        // });
        // event.on('directionChanged', function(message, cause) {  //chưa dùng
        //     console.log("directionChanged");
        // });

        // event.on('muted', function(data) { //chưa dùng
        //     console.log("muted");
        //     callback(data);
        // })
        // event.on('unmuted', function(data) { //chưa dùng
        //     console.log("unmuted");
        //     callback(data);
        // })
        // event.on('registered', function(e){
        //     webRTC.cus.isRegister = true;
        //     webRTC.cus.extension  = webRTC.config.extension;
        //     console.log("registered");
        // });
        // event.on('unregistered', function(e){
        //     webRTC.cus.isRegister = false;
        //     console.log("unregistered");
        // });
        // event.on('registrationFailed', function(e){
        //     webRTC.cus.isRegister = false;
        //     console.log("registrationFailed");
        //     alert("WebRTC registration failed.");
        // });        
        // event.on('message', function(e){ //chưa dùng
        //     console.log("message");
        // });
        // event.on('outOfDialogReferRequested', function(e){ //chưa dùng
        //     console.log("outOfDialogReferRequested");
        // });
        // event.on('transportCreated', function(e){ //chưa dùng
        //     console.log("transportCreated");
        // });
    },

    //custom
    onCallback: function (type, data) {
        switch (type) {
            case 'invite': case 'progress':
                // $("#frm-keyboard #call").removeClass('active').attr('onclick','Calling(this)').find('i.fa-spinner').remove();

                // var parrams = {
                //     'fromnumber': webRTC.cus.calltype=="OutboundExtension"?webRTC.cus.extension:webRTC.cus.phone,
                //     'tonumber': webRTC.cus.calltype=="OutboundExtension"?webRTC.cus.phone:webRTC.cus.extension,
                //     'calltype': webRTC.cus.calltype,
                //     'callrefid': webRTC.cus.callrefid,

                //     'channel': webRTC.session.remoteIdentity.uri.toString(),
                //     'destchannel': webRTC.session.localIdentity.uri.toString(),
                //     'extension': webRTC.cus.extension,
                //     'invite': 0,                    
                //     'transfer': 0,
                //     'linkedid': webRTC.cus.id,
                //     'uniqueid': webRTC.cus.id,
                //     'calldate' : webRTC.getDate()
                // }
                call_ringging();
                console.log("event-------------------- " + type);
                // call_ringging(parrams,"webRTC");

                break;
            case 'accepted':
                // if(webRTC.cus.callrefid !=""){
                //     var parrams = {
                //         'fromnumber': webRTC.cus.calltype=="OutboundExtension"?webRTC.cus.extension:webRTC.cus.phone,
                //         'tonumber': webRTC.cus.calltype=="OutboundExtension"?webRTC.cus.phone:webRTC.cus.extension,
                //         'calltype': webRTC.cus.calltype,
                //         'callrefid': webRTC.cus.callrefid,

                //         'channel': webRTC.session.remoteIdentity.uri.toString(),
                //         'destchannel': webRTC.session.localIdentity.uri.toString(),
                //         'extension': webRTC.cus.extension,
                //         'invite': 0,                    
                //         'transfer': 0,
                //         'linkedid': webRTC.cus.callrefid,
                //         'uniqueid': webRTC.cus.callrefid,
                //         'calldate' : webRTC.getDate()
                //     }
                //     console.log("parrams---------------------------------------");
                //     console.log(parrams);
                //     call_answered(parrams,"webRTC");
                //     // this.audioAction("stop");
                // }else{
                //     // console.log("parrams------NOOOOOOOOOOÔ----------");
                //     //trường hợp này là k có process mà nhảy vào accept
                // }             

                break;
            case 'terminated':
                // $("#frm-keyboard #call").removeClass('active').attr('onclick','Calling(this)').find('i.fa-spinner').remove();

                // var parrams = {
                //     'fromnumber': webRTC.cus.calltype=="OutboundExtension"?webRTC.cus.extension:webRTC.cus.phone,
                //     'tonumber': webRTC.cus.calltype=="OutboundExtension"?webRTC.cus.phone:webRTC.cus.extension,
                //     'calltype': webRTC.cus.calltype,
                //     'callrefid': webRTC.cus.callrefid || "00",

                //     'channel': webRTC.session.remoteIdentity.uri.toString(),
                //     'destchannel': webRTC.session.localIdentity.uri.toString(),
                //     'extension': webRTC.cus.extension,
                //     'invite': 0,                    
                //     'transfer': 0,
                //     'linkedid': webRTC.cus.callrefid,
                //     'uniqueid': webRTC.cus.callrefid,
                //     'calldate' : webRTC.getDate(),
                //     'duration' : 0,
                // }
                // call_hangup(parrams,"webRTC");
                // this.audioAction("stop");
                break;
            case 'click2call': //chưa dùng
                // $.ajax({    
                //     url:BASE_URL + "callcenter/click2call_saveticket/",
                //     type: "POST",
                //     data: data,
                //     success: function(data){    
                //         // console.log(data);                                                                                              
                //     },
                //     beforeSend:function(data) {  
                //     },
                //     complete: function(data){
                //     }                                                                                                       
                // })
                break;
        }
        // {fromnumber: "3001", tonumber: "8153", calltype: "OutboundExtension", callrefid: "1594867160.4613", channel: "SIP/3001-00000e72", …}
        // calldate: "2020-07-16 09:39:38"
        // callrefid: "1594867160.4613"
        // calltype: "OutboundExtension"
        // channel: "SIP/3001-00000e72"
        // destchannel: "SIP/8153-00000e73"
        // extension: "3001"
        // fromnumber: "3001"
        // invite: 0
        // linkedid: "1594867160.4613"
        // tonumber: "8153"
        // transfer: 0
        // uniqueid: "1594867160.4613"
        // __proto__: Object
    },
    getDate: function () {
        var today = new Date();
        var dd = String(today.getDate()).padStart(2, '0');
        var mm = String(today.getMonth() + 1).padStart(2, '0'); //January is 0!
        var yyyy = today.getFullYear();
        var hu = String(today.getHours()).padStart(2, '0');
        var mi = String(today.getMinutes()).padStart(2, '0');
        var se = String(today.getSeconds()).padStart(2, '0');
        return yyyy + '-' + mm + '-' + dd + ' ' + hu + ':' + mi + ':' + se;
    }
}

$(window).on("beforeunload", function () {
    console.log('beforeunload');
    // webRTC.unregister();
});

function changeStatusAgent(type) {
    console.log("changeStatusAgent = " + type);
}



function call_ringging(data, typeRTC = "") {

}
function call_answered(data, typeRTC = "") {
    // {
    //     calldate: "2022-11-17 12:53:01"
    //     callrefid: "dh2oom7gk2f2sqtc5oq8"
    //     calltype: "OutboundExtension"
    //     channel: "sip:99999@belkinlinksys2.concentrix.com"
    //     destchannel: "sip:30016@belkinlinksys2.concentrix.com"
    //     extension: "30016"
    //     fromnumber: "30016"
    //     invite: 0
    //     linkedid: "dh2oom7gk2f2sqtc5oq8"
    //     tonumber: "99999"
    //     transfer: 0
    //     uniqueid: "dh2oom7gk2f2sqtc5oq8"
    // }

    // {
    //     allvals: {}
    //     callaction: ""
    //     callrefid: "1668660329.323"
    //     calltype: "outbound"
    //     channel: "SIP/30016-00000087"
    //     dstchannel: "PJSIP/30019-00000069"
    //     extension: "30016"
    //     fromnumber: "30016"
    //     lastStatus: "ringing"
    //     queuenum: ""
    //     starttime: "2022-11-16 20:45:29"
    //     tonumber: "30019"
    // }

    let callInfo = {
        allvals: {},
        callaction: "",
        callrefid: data.callrefid,
        calltype: data.calltype == "OutboundExtension" ? "outbound" : "inbound",
        channel: data.channel,
        dstchannel: data.dstchannel,
        extension: data.extension,
        fromnumber: data.fromnumber,
        lastStatus: "answered",
        queuenum: "",
        starttime: data.calldate,
        tonumber: data.tonumber,
    }
    // $.miPhone.viewScreenCalling('out', callInfo.tonumber, callInfo);

}
function call_hangup(data, typeRTC = "") {

}
