const console = require('./safe-log');
const express = require('express');
const router = express.Router();
const app = express();
var restClient = require('node-rest-client').Client;
var mysql = require('mysql');
var moment = require('moment');
var tls = require('tls');
var fs = require('fs');
// Same output as the former 'btoa' package (it was only installed transitively via ari-client)
var btoa = function (str) { return Buffer.from(String(str), 'binary').toString('base64'); };
require('events').EventEmitter.defaultMaxListeners = Infinity;
var chonve_ApiToken = null;
require('dotenv').config()
const { requireInternalKey, refuseUnknownRoute, protectSockets, logRefusal } = require('./access-guard');
const { onOwnExtension } = require('./extension-gate');
const { isQueue, isPenalty, isPhone, isReason } = require('./pbx-input');
const { postWebhook, isOwnWebhook } = require('./webhook-post').createWebhookPost({
    publicUrl: process.env.MICTI_PUBLIC_URL,
    port: process.env.SOCKET_FRESHDESK_PORT,
    key: process.env.API_KEY_INTERNAL,
});

const db_host = process.env.DB_HOST;
const db_port = process.env.DB_PORT;
const db_user = process.env.DB_USER;
const db_pass = process.env.DB_PASS;
const db_database = process.env.DB_DATABASE;

const ami_host = process.env.AMI_HOST;
const ami_port = process.env.AMI_PORT;
const ami_user = process.env.AMI_USER;
const ami_pass = process.env.AMI_PASS;
const socket_port = process.env.SOCKET_CTI_PORT;

var server = require('http').createServer(app).listen(socket_port, function () {
    console.log('listening on *:' + socket_port);
});
//Connect database
var connDB = null;

app.use('/', router);
app.get('/', function (req, res) {
    console.log('Home');
    res.send("Socket connected");
});
// Every other route is for cti-backend only
app.use(requireInternalKey(process.env.API_KEY_INTERNAL));
var bodyParser = require('body-parser');
app.use(bodyParser.json()); // support json encoded bodies
app.use(bodyParser.urlencoded({ extended: true }));
app.use(function (err, req, res, next) {
    if (err) console.log(err);
    next();
});

//SOCKET IO
var arrRoom = new Array(), arrWebhook = new Array(), arrToken = {}, flagEvent = [];
var arrAbadon = [];
var arrDialState = [];
var arrQueueEvent = [];
var io = require('socket.io')(server);
protectSockets(io, process.env.CTI_JWT_SECRET, ['userConnect', 'loginQueuev3', 'logoutQueuev2', 'pauseQueuev2']);
// var io = require('socket.io').listen(server,{pingTimeout:7000});

//AMI 

var ami = new require('asterisk-manager')(ami_port, ami_host, ami_user, ami_pass, true);

ami.keepConnected();
ami.on('error', function (err) {
    console.log(err);
    throw err;
});
app.post('/addBlacklist', function (req, res) {
    sendBlacklistResult(res, actionAddBlacklist(req.body));
})
app.post('/removeBlacklist', function (req, res) {
    sendBlacklistResult(res, actionRemoveBlacklist(req.body));
})
function sendBlacklistResult(res, result) {
    res.status(result.code).send(result);
}
app.get('/restartWebhook', function (req, res) {
    let data = req.query;
    if (data && typeof (data.secret) && data.secret != null && data.secret != "") {
        let sql = "select * from groups where secret = ?";
        connDB = mysql.createConnection({
            host: db_host,
            user: db_user,
            password: db_pass,
            database: db_database,
        });
        connDB.connect(function (err) {
            if (err) console.log('Error Connect DB', err);
            connDB.query(sql, [String(data.secret)], function (err, rows, fields) {
                if (err) {
                    console.log({ "error": "code error" })
                }
                else {
                    connDB.end(function (err) {
                        if (err) console.log('Error EndConnect DB', err);
                    });
                    if (rows.length > 0) {
                        console.log("restart webhook success");
                        getWebhookInfo()
                        // if (timeIntervalCheck === false) {
                        // timeIntervalCheck = setTimeout(function () {
                        //     getWebhookInfo();
                        // }, 3000)
                        // }
                    }
                }

            })

        })
        res.send({ "code": 200, "message": "reload success" });
    }
    else {
        res.send({ "code": 400, "message": "secret not valid" });
    }
})
getWebhookInfo();
var ami = new require('asterisk-manager')(ami_port, ami_host, ami_user, ami_pass, true);
// In case of any connectiviy problems we got you coverd.
ami.keepConnected();
// Listen for any/all AMI events.

// var arrInboundSurvey = [];

/** Webhook of the tenant owning the queue, when this tenant receives queue events */
function queueWebhookUrl(queue) {
    let url = null;
    Object.keys(arrWebhook).forEach(e => {
        const hook = arrWebhook[e];
        if (hook['queues'].indexOf(queue) > -1 && hook['webhook_info'] && hook['webhook_info']['call'] && hook['webhook_info']['call'].indexOf('QueueSummary') > -1 && hook['webhook_url'] && hook['webhook_url']['callcenter']) {
            url = hook['webhook_url']['callcenter'];
        }
    })
    return url;
}
function postQueueEvent(event, data) {
    const url = queueWebhookUrl(data.queue);
    if (url === null) return;
    postWebhook(url, { event: event, value: { ...data, connector_server: process.env.AMI_ALIAS }, Object: "call" });
}
ami.on('queuememberpause', function (data) {
    postQueueEvent("monitor3", data);
})
ami.on('queuecallerabandon', function (data) {
    if (arrDid.hasOwnProperty(data.uniqueid)) delete arrDid[data.uniqueid];
    if (data.event.toUpperCase() == "QUEUECALLERABANDON" || data.event == 'QueueCallerAbandon') {
        if (arrQueueEvent.hasOwnProperty(data.linkedid)) {
            if (data.connectedlinenum != '<unknown>') {
                let ringtime = parseInt(data.holdtime);
                arrQueueEvent[data.linkedid]['ringnoanswer'].forEach(e => {
                    ringtime = ringtime - parseInt(e.ringtime);
                });
                arrQueueEvent[data.linkedid]['ringnoanswer'].push({ 'extension': data.connectedlinenum, 'ringtime': ringtime });
            }
            data.ringnoanswer = arrQueueEvent[data.linkedid]['ringnoanswer'];
        }
        let flag = false;
        if (arrAbadon.hasOwnProperty(data.uniqueid)) {
            delete arrAbadon[data.uniqueid];
        } else {
            let did = null;
            if (arrDidNew.hasOwnProperty(data.linkedid)) {
                did = arrDidNew[data.linkedid];
            }
            setTimeout(() => {
                delete arrDidNew[data.linkedid];
            }, 1000);
            let webhook_select = "";
            for (e in arrWebhook) {
                if (arrWebhook[e]['queues'].indexOf(data.queue) > -1) {
                    flag = true;
                    webhook_select = arrWebhook[e];
                    break;
                }
            }
            if (flag) {
                if (webhook_select['webhook_type']['callcenter'] == "default") {
                    if (webhook_select['webhook_info'] && webhook_select['webhook_info']['call'] && webhook_select['webhook_info']['call'].indexOf('abandon') > -1 && webhook_select['webhook_url'] && webhook_select['webhook_url']['callcenter']) {
                        let params = {
                            object: 'call',
                            event: 'abandon',
                            value: {
                                callrefid: data.linkedid,
                                calldate: getTimeFormat(new Date()),
                                starttime: getAnsweredTime(getTimeFormat(new Date()), parseInt(data.holdtime)),
                                fromnumber: data.calleridnum,
                                tonumber: null,
                                queue: data.exten,
                                duration: data.holdtime,
                                ringnoanswer: data.ringnoanswer,
                                status: 'abandon',
                                endtime: getTimeFormat(new Date()),
                                connector_server: process.env.AMI_ALIAS,
                                did: did
                            }
                        }
                        let url = webhook_select['webhook_url']['callcenter'];
                        arrAbadon[data.linkedid] = {
                            params: params,
                            url: url,
                            is_send: false,
                        }
                    }
                }
            }
        }
    }
})
ami.on('queuecallerjoin', function (data) {
    if (!arrQueueEvent.hasOwnProperty(data.linkedid)) {
        arrQueueEvent[data.linkedid] = {
            'entertime': getTimeFormat(new Date()),
            'ringnoanswer': [],
        }
    }
});
ami.on('queuecallerleave', function (data) {
    if (arrQueueEvent.hasOwnProperty(data.linkedid)) {
        delete arrQueueEvent[data.linkedid];
    }
});
ami.on('cdr', function (data) {
    if (arrDid.hasOwnProperty(data.uniqueid)) delete arrDid[data.uniqueid];
})
ami.on('queuememberremoved', function (data) {
    console.log(data);
    postQueueEvent("monitor2", data);
})
ami.on('queuememberadded', function (data) {
    console.log(data);
    postQueueEvent("monitor2", data);
})
var arrTransfer = [];
// Voicemail left in a queue: its recording goes with the abandoned call sent at hangup
ami.on('managerevent', function (data) {
    if (data.event == "Newexten" && data.application == "Record") {
        console.log('VOICE_MAIL =========>', JSON.stringify(data));
        let webhook_select = false;
        let voicemail = data.context;
        for (let key in arrWebhook) {
            if (arrWebhook[key].voice_mail == voicemail) {
                webhook_select = arrWebhook[key];
            }
        }
        if (webhook_select != false) {
            let recordingFile = (data.appdata).split(',')[0];
            recordingFile = recordingFile.replace('data/callrecording/', '');
            recordingFile = recordingFile.replace('var/spool/asterisk/monitor/', '');
            recordingFile = recordingFile.substr(1);
            let recording_url = webhook_select['recording_url'] + 'cvf.php?f=';
            let recording_file = (recording_url + encodeDataToBase(recordingFile));
            if (arrAbadon.hasOwnProperty(data.linkedid)) {
                console.log(getTimeFormat(new Date()), 'SET VOICE MAIL RECORDING');
                arrAbadon[data.linkedid].params.value.recording_file = recording_file;
            }
        }
    }
});
function isQueueNumber(queue) {
    if (isQueue(queue)) return true;
    logRefusal('queue ' + queue + ' (not a queue number)');
    return false;
}
//Socket.io logic here: an Agent joins, leaves and pauses the queues of the own extension, nothing is sent back
io.sockets.on('connection', function (socket) {
    socket.setMaxListeners(0);
    onOwnExtension(socket, 'userConnect', function (data) {
        console.log(getTimeFormat(new Date()) + ' | Extension ' + data.extension + ' connected');
    });
    socket.on('disconnect', function () {
        leaveRoomBySocketID(socket);
    });

    //v3
    onOwnExtension(socket, 'loginQueuev3', function (data) {
        if (!isQueueNumber(data.queue)) return;
        let channel = 'Local/' + data.extension + '@from-queue/n';
        let penalty = isPenalty(data.penalty) ? data.penalty : '0';
        var queueAddInfo = {
            'action': 'queueadd',
            'interface': channel,
            'queue': data.queue,
            'membername': data.extension,
            'stateinterface': 'hint:' + data.extension + '@ext-local',
            "penalty": penalty
        }, queueLogInfo = {
            'action': 'queuelog',
            'interface': channel,
            'queue': data.queue,
            'event': 'AGENTLOGIN',
            'message': data.extension
        }
        ami.action(queueAddInfo, function (errA, resA) {
            if (resA.response == 'Success') {
                ami.action(queueLogInfo, function (errB, resB) {
                    if (resB.response == 'Success') {
                        debug('Success LoginQueue', resB);
                    }
                })
            } else {
            }
        })
        debug('queueAddInfo', queueAddInfo);
        debug('queueLogInfo', queueLogInfo);
    })
    onOwnExtension(socket, 'logoutQueuev2', function (data) {
        if (!isQueueNumber(data.queue)) return;
        let channel = 'Local/' + data.extension + '@from-queue/n';
        var queueRemoveInfo = {
            'action': 'queueremove',
            'interface': channel,
            'queue': data.queue
        };
        debug('queueRemoveInfo', queueRemoveInfo);
        ami.action(queueRemoveInfo, function (err, res) {
            if (err) {
                debug('Error LogoutQueue', err);
            } else {
                debug('Success LogoutQueue', res);
            }
        })
    });
    onOwnExtension(socket, 'pauseQueuev2', function (data) {
        if (!isQueueNumber(data.queue)) return;
        let channel = 'Local/' + data.extension + '@from-queue/n';
        let actionType = (data.paused) ? 'pause' : 'unpause'
        let reason = 'ACW';
        var command = 'queue ' + actionType + ' member ' + channel + ' queue ' + data.queue + ' reason \"' + reason + '\"';
        console.log(command);
        ami.action({ 'action': 'command', 'command': command }, function (err, res) {
            if (err) {
                console.log('Error Pause/UnPause', err);
            }
            if (res.response == 'Success') {
                console.log('Success Pause/UnPause ', res);
            }
        });
    });
});
function callApi(url = "", message = "") {

    requestify.get(url).then(function (res) {
        //console.log(res.getBody().message + message);
    })
}
function encodeDataToBase(data) {
    return Buffer.from(data).toString('base64');
}
function checkRoomByExtensionOrQueues(typeVal, typeCheck = 'ext') {
    roomName = false;
    if (arrRoom instanceof Array && typeVal != '') {
        Object.keys(arrRoom).forEach(function (room) {
            var info = arrRoom[room];
            if (typeCheck == 'ext' && (info.extension == typeVal)) {
                roomName = room;
                return;
            }
            if (typeCheck == 'ext' && (info.extensionView.indexOf(typeVal) > -1)) {
                roomName = room;
                return;
            }
            if (typeCheck == 'queue' && (info.queues.indexOf(typeVal) > -1)) {
                roomName = room;
                return;
            }
        });
    }
    return roomName;
}

function leaveRoomBySocketID(socket) {
    if (arrRoom instanceof Array) {
        Object.keys(arrRoom).forEach(function (room) {
            var info = arrRoom[room];
            if (typeof info.socketId != 'undefined' && info.socketId == socket.id) {
                console.log('User disconnect - ', socket.id);
                // updateUserOnOff('disconnect', arrRoom[room].onUser);   //Update status user offline
                socket.leave(room);
                delete arrRoom[room];
            }
        });
    }
}
function getWebhookInfo() {
    arrWebhook = new Array()
    let connDB = mysql.createConnection({
        host: db_host,
        user: db_user,
        password: db_pass,
        database: db_database,
        port: db_port,
    });
    connDB.connect(function (err) {
        if (err) console.log('Error Connect DB', err);
        queryGetWebhookInfo = "SELECT g.id,g.did, g.groupName,g.secret,g.config, g.socket_url, g.webhook_url, g.webhook_info,g.recording_url,g.voice_mail_context as voice_mail,g.webhook_external,g.api_status,g.webhook_type,g.webhook_custom_var, (SELECT GROUP_CONCAT(CONCAT_WS('##',gh.extensions, gh.queues) SEPARATOR '$$') FROM group_hotline gh WHERE gh.groupId = g.id AND gh.status='publish') AS hl_exts_queues FROM groups g WHERE  g.webhook_active > 0 AND g.status = 'active' AND g.api_status= 'enable'";
        connDB.query(queryGetWebhookInfo, function (err, rows, fields) {
            if (err) console.log('Error Query DB', err);
            rows.forEach(function (item, index) {
                keyHookName = 'webhook-' + item.id;
                if (!(keyHookName in arrWebhook) && item.hl_exts_queues != null) {
                    queues = new Array();
                    extensions = new Array();
                    did = new Array();

                    hl_exts_queues = item.hl_exts_queues.split('$$');
                    hl_exts_queues.forEach(function (hlInfo, indexHl) {
                        hlInfo = hlInfo.split('##');
                        extTmp = hlInfo[0].split(','); //extensions

                        extTmp.forEach(function (ext) {
                            if (extensions.indexOf(ext) === -1 && ext.length < 6) {
                                extensions.push(ext);
                            }
                            else if (did.indexOf(ext) === -1 && ext.length > 7) {
                                did.push(ext);
                            }
                            if (item.config != null) {
                                arrToken[ext] = JSON.parse(item.config);
                            }
                        });

                        queueTmp = hlInfo[1].split(','); //queues
                        queueTmp.forEach(function (q) {
                            if (queues.indexOf(q) === -1) {
                                queues.push(q);
                            }
                        });
                    });
                    if (item.did != null) {
                        arraydid = item.did.split(',');
                        arraydid.forEach(e => {
                            if (e.length > 7) {
                                did.push(e);
                            }
                        })
                    }
                    //th lấy danh sách did forward
                    item.did = did;
                    //console.log('item WEBHOOK ',item);
                    item.extensions = extensions;
                    // listExtension= listExtension.concat(extensions);
                    item.queues = queues;
                    item.webhook_info = item.webhook_info != '' && item.webhook_info != 'null' ? JSON.parse(item.webhook_info) : {};
                    item.webhook_external = item.webhook_external != '' && item.webhook_external != 'null' ? JSON.parse(item.webhook_external) : {};
                    item.webhook_url = item.webhook_url != null ? JSON.parse(item.webhook_url) : {};
                    item.webhook_type = item.webhook_type != '' && item.webhook_type != 'null' ? JSON.parse(item.webhook_type) : {};
                    //console.log('item WEBHOOK updated',item);
                    arrWebhook[keyHookName] = item;

                }

            });
            Object.keys(arrWebhook).forEach(function (name) {
                const url = arrWebhook[name].webhook_url.callcenter;
                const kind = !url ? 'none' : isOwnWebhook(url) ? 'internal' : 'external';
                console.log('Webhook config loaded:', name, 'extensions', arrWebhook[name].extensions.join(','), 'queues', arrWebhook[name].queues.join(','), 'webhook', kind);
            });
            connDB.end(function (err) {
                if (err) console.log('Error EndConnect DB', err);
            });
        });

    });
    // connDB.end(); 
}

function pushCallLog(webhook_select, uniqueid) {
    let calltype = "calllog";
    // console.log('webhook_select: ', webhook_select)
    if (arrCompleteCall.hasOwnProperty(uniqueid)) {
        let data = arrCompleteCall[uniqueid];
        let url = webhook_select['webhook_external']['callcenter'][calltype]['link'];
        let config = webhook_select['webhook_external']['callcenter']['config'];
        let method = webhook_select['webhook_external']['callcenter'][calltype]['method'];
        let option = [];
        if (method == 'GET') {
            url += '?';
            Object.keys(config).forEach(e => {
                if (config[e]['in'].indexOf(calltype) > -1) {
                    switch (e) {
                        case 'callid':
                            option.push(config[e].alias + "=" + uniqueid);
                            break;
                        case 'duration':
                            option.push(config[e].alias + "=" + data.duration);
                            break;
                        case 'status':
                            if (data.disposition == 'NO ANSWER') data.disposition = data.disposition.replace(' ', '_');
                            option.push(config[e].alias + "=" + data.disposition);
                            break;
                        case 'calldate':
                            option.push(config[e].alias + "=" + (data.starttime.trim()).replace(' ', '-'));
                            break;
                        case 'extension':
                            option.push(config[e].alias + "=" + arrDialState[uniqueid].extension);
                            break;
                        case 'phone':
                            option.push(config[e].alias + "=" + arrDialState[uniqueid].phone);
                            break;
                        case 'recordingfile':
                            let recording_file = null;
                            let recFile = "";
                            if (data.disposition.toLowerCase() == 'answered') {
                                if (arrRecordingFile.hasOwnProperty(uniqueid)) {
                                    // console.log(arrRecordingFile[uniqueid]);
                                    recFile = arrRecordingFile[uniqueid]['recordingfile'].substr(1);
                                    let recording_url = arrDialState[uniqueid]['recordingurl'] + 'cvf.php?f=';
                                    recording_file = (recording_url + encodeDataToBase(recFile));
                                }
                            }
                            option.push(config[e].alias + "=" + recording_file);
                            break;
                        case 'secret':
                            option.push(config[e].alias + "=" + config[e].value);
                            break;
                    }
                }
            });
            option = option.join('&');
            url += option;
            if (url != "") {
                if (arrDialState[uniqueid]['extension'] == '1007') {
                    console.log(url.split('?')[0]);
                } else {
                    console.log('--- Completed: ' + getTimeFormat(new Date()) + ' - > ' + arrDialState[uniqueid]['extension'] + ' ' + arrDialState[uniqueid]['calltype'] + ' ' + arrDialState[uniqueid]['phone'] + ' ---');
                    sendGetRequest(url, method);
                    delete arrAbadon[arrDialState[data.uniqueid].linkedid];
                }
                setTimeout(function () {
                    delete arrDialState[uniqueid];
                    delete arrCompleteCall[uniqueid];
                    delete arrRecordingFile[uniqueid];
                }, 1000);
                // console.log(arrDialState[uniqueid].extension+' kết thúc');
            }
        }
        // else{
        //     console.log(arrDialState[uniqueid]);
        // }
    }
}
function sendGetRequest(url, method) {
    let request = require('@cypress/request');
    if (method == 'GET') {
        console.log('*** ' + getTimeFormat(new Date()) + ' | ' + url.split('?')[0])
        request.get(url, function (err, res, body) {
            if (err) console.log('Error', err);
            else console.log(body); console.log('----------------------------');
        })
    }
}
function formatTime(val) {
    if (val < 10) {
        val = "0" + val;
    }
    return val;
}
function getTimeFormat(today) {
    return formatTime(today.getFullYear()) + "-" + formatTime(today.getMonth() + 1) + "-" + formatTime(today.getDate()) + ' ' + formatTime(today.getHours()) + ':' + formatTime(today.getMinutes()) + ':' + formatTime(today.getSeconds());
}
function json2xml(o, tab) {
    var toXml = function (v, name, ind) {
        var xml = "";
        if (v instanceof Array) {
            for (var i = 0, n = v.length; i < n; i++)
                xml += ind + toXml(v[i], name, ind + "\t") + "\n";
        }
        else if (typeof (v) == "object") {
            var hasChild = false;
            xml += ind + "<" + name;
            for (var m in v) {
                if (m.charAt(0) == "@")
                    xml += " " + m.substr(1) + "=\"" + v[m].toString() + "\"";
                else
                    hasChild = true;
            }
            xml += hasChild ? ">" : "/>";
            if (hasChild) {
                for (var m in v) {
                    if (m == "#text")
                        xml += v[m];
                    else if (m == "#cdata")
                        xml += "<![CDATA[" + v[m] + "]]>";
                    else if (m.charAt(0) != "@")
                        xml += toXml(v[m], m, ind + "\t");
                }
                xml += (xml.charAt(xml.length - 1) == "\n" ? ind : "") + "</" + name + ">";
            }
        }
        else {
            xml += ind + "<" + name + ">" + v.toString() + "</" + name + ">";
        }
        return xml;
    }, xml = "";
    for (var m in o)
        xml += toXml(o[m], m, "");
    return tab ? xml.replace(/\t/g, tab) : xml.replace(/\t|\n/g, "");
}
function FormatSec(sec_num) {
    var hours = Math.floor(sec_num / 3600);
    var minutes = Math.floor((sec_num - (hours * 3600)) / 60);
    var seconds = sec_num - (hours * 3600) - (minutes * 60);

    if (hours < 10) { hours = "0" + hours; }
    if (minutes < 10) { minutes = "0" + minutes; }
    if (seconds < 10) { seconds = "0" + seconds; }
    var time = hours + ':' + minutes + ':' + seconds;
    return time;
}
function checkExtension(channel) {
    if (typeof channel == 'undefined') return null;
    let checkExt = null;
    if (channel.match('SIP/') != null) {
        checkExt = channel.substring(channel.lastIndexOf("SIP/") + 4, channel.lastIndexOf("-"));
    } else if (channel.match('PJSIP/') != null) {
        checkExt = channel.substring(channel.lastIndexOf("PJSIP/") + 6, channel.lastIndexOf("-"));
    } else if (channel.match('Local/') != null) {
        checkExt = channel.substring(channel.lastIndexOf("Local/") + 6, channel.lastIndexOf("@"));
    } else if (channel.match('local/') != null) {
        checkExt = channel.substring(channel.lastIndexOf("local/") + 6, channel.lastIndexOf("@"));
    }
    return checkExt;
}
function addMinutes(date, minutes) {
    return new Date(date.getTime() - minutes * 60000);
}
function getAnsweredTime(calldate, billsec) {
    let t = new Date(calldate);
    t.setSeconds(t.getSeconds() + billsec);
    return getTimeFormat(t)
}

arrTest = [];
function printlog(mess) {
    console.log(getTimeFormat(new Date) + ' | ' + mess);
}
var arrDialState = [];
function makeCallError(data) {
    let ext = data.extension, phone = data.phone, type = data.type;
    let index = false;
    for (e in arrWebhook) {
        if (arrWebhook[e]['extensions'].indexOf(ext) > -1) {
            index = true;
            webhook_select = arrWebhook[e];
            break;
        }
    }
    if (index) {
        let params = {
            object: 'call',
            event: 'dialerror',
            value: {
                status: data.code,
                code: data.code,
                message: data.message,
                extension: ext,
                calltype: 'OutboundExtension',
                calldate: getTimeFormat(new Date()),
                fromnumber: ext,
                tonumber: phone
            }
        }
        sendPostRequestv2(webhook_select['webhook_url']['callcenter'], params);
        delete arrCallError[data.linkedid];
    }
}
/** Keeps the state of the call (answer time, status, end); the event itself is sent by makeCallEventv2 */
function makeCallEvent(type, callid) {

    let params = {
        object: 'call',
        event: type,
        value: {}
    }
    if (arrDialState.hasOwnProperty[callid]) {

    }
    let data = JSON.parse(JSON.stringify(arrDialState[callid]));
    params.value = data;
    switch (type) {
        case 'ringing':
            break;
        case 'invalid':
            break;
        case 'other':
            break;
        case 'answered':
            data.status = 'answered';
            data.answertime = getTimeFormat(new Date());
            arrDialState[callid]['answertime'] = getTimeFormat(new Date());
            arrDialState[callid]['status'] = 'answered';
            break;
        case 'hangup':
            data.endtime = getTimeFormat(new Date());
            params.value.endtime = getTimeFormat(new Date());
            params.value.duration = getDurationTime(getTimeFormat(new Date()), arrDialState[callid]['starttime']);
            params.value.billsec = (data.status == 'answered') ? getDurationTime(getTimeFormat(new Date()), arrDialState[callid]['answertime']) : 0;
            break;
        case 'cdr':
            if (data.status == 'answered') {
                params.event = 'completed';
                params.value.duration = arrCompleteCall[callid]['duration'];
                params.value.billsec = arrCompleteCall[callid]['billableseconds'];
                params.value.recording_file = "";
                if (arrRecordingFile.hasOwnProperty(callid)) {
                    let recFile = arrRecordingFile[callid]['recordingfile'].substr(1);
                    let recording_url = data.recordingurl + 'cvf.php?f=';
                    params.value.recording_file = (recording_url + encodeDataToBase(recFile));
                }
                else if (arrRecordingFile.hasOwnProperty(arrDialState[callid]['destlinkedid'])) {
                    let recFile = arrRecordingFile[arrDialState[callid]['destlinkedid']]['recordingfile'].substr(1);
                    let recording_url = data.recordingurl + 'cvf.php?f=';
                    params.value.recording_file = (recording_url + encodeDataToBase(recFile));
                }
            } else {
                params.event = 'misscall';
                params.value.recording_file = "";
                params.value.duration = arrCompleteCall[callid]['duration'];
                params.value.billsec = '0';
            }
            break;
    }
    let url = params.value.webhookurl;
    delete params.value.webhookurl;
    delete params.value.recordingurl;
    if (params.value.calltype == 'Local') return;
    if (params.event == 'completed' || params.event == 'misscall') {
        setTimeout(() => { flagEvent[params.value.callrefid] = true; }, 1000);
        setTimeout(() => {
            if (arrDialState.hasOwnProperty(params.value.callrefid)) delete arrDialState[params.value.callrefid];
            if (arrQueue.hasOwnProperty(params.value.callrefid)) delete arrQueue[params.value.callrefid];
            if (flagEvent.hasOwnProperty(params.value.callrefid)) delete flagEvent[params.value.callrefid];
        }, 5000);
    }
}
function makeCallEventv2(type, callid) {

    let params = {
        object: 'call',
        event: type,
        value: {}
    }
    if (arrDialState.hasOwnProperty[callid]) {

    }
    let data = JSON.parse(JSON.stringify(arrDialState[callid]));
    params.value = data;
    switch (type) {
        case 'ringing':
            break;
        case 'invalid':
            break;
        case 'other':
            break;
        case 'answered':
            data.status = 'answered';
            data.answertime = getTimeFormat(new Date());
            arrDialState[callid]['answertime'] = getTimeFormat(new Date());
            arrDialState[callid]['status'] = 'answered';
            break;
        case 'hangup':
            data.endtime = getTimeFormat(new Date());
            params.value.endtime = getTimeFormat(new Date());
            params.value.duration = getDurationTime(getTimeFormat(new Date()), arrDialState[callid]['starttime']);
            params.value.billsec = (data.status == 'answered') ? getDurationTime(getTimeFormat(new Date()), arrDialState[callid]['answertime']) : 0;
            break;
        case 'cdr':
            if (data.status == 'answered') {
                params.event = 'completed';
                params.value.duration = arrCompleteCall[callid]['duration'];
                params.value.billsec = arrCompleteCall[callid]['billableseconds'];
                params.value.recording_file = "";
                if (arrRecordingFile.hasOwnProperty(callid)) {
                    let recFile = arrRecordingFile[callid]['recordingfile'].substr(1);
                    let recording_url = data.recordingurl + 'cvf.php?f=';
                    params.value.recording_file = (recording_url + encodeDataToBase(recFile));
                }
                else if (arrRecordingFile.hasOwnProperty(arrDialState[callid]['destlinkedid'])) {
                    let recFile = arrRecordingFile[arrDialState[callid]['destlinkedid']]['recordingfile'].substr(1);
                    let recording_url = data.recordingurl + 'cvf.php?f=';
                    params.value.recording_file = (recording_url + encodeDataToBase(recFile));
                }
            } else {
                params.event = 'misscall';
                params.value.recording_file = "";
                params.value.duration = arrCompleteCall[callid]['duration'];
                params.value.billsec = '0';
            }
            break;
    }
    let url = params.value.webhookurl;
    delete params.value.webhookurl;
    delete params.value.recordingurl;
    if (params.value.calltype == 'Local') return;
    if (params.event == 'completed' || params.event == 'misscall') {
        setTimeout(() => { flagEvent[params.value.callrefid] = true; }, 1000);

    }
    sendPostRequestv2(url, params);

}
var arrCallError = [];
var arrQueue = [];
var arrDid = [];
ami.on('dialbegin', function (data) {
    // console.log(data);
    if (typeof data.channel != 'undefined' && data.channel != '') {
        let flag = false, extension = '', extensiondes = '', calltype = '', webhook_select = {}, type = '', fromnumber = '', tonumber = '', extNum = '', extension2 = '', calltype2 = "", url_ringing = "", queue = null, option = [], agentId = "", did = null;
        if (data.context == 'ext-queues') {
            did = data.destcalleridnum;
            queue = data.exten;
            arrQueue[data.linkedid] = {
                "queue": queue,
                "did": did
            };
            if (!arrDid.hasOwnProperty(data.destlinkedid)) arrDid[data.destlinkedid] = did;
        }
        else if ((data.context == 'agentqueue' || data.channel.match('from-queue') != null) || ((data.context == 'macro-dial-one' || data.context == 'macro-dial') && data.calleridnum.charAt(0) != '1' && data.calleridnum.length > 8 && data.destcalleridnum == data.dialstring && data.exten == 's' && data.destexten == data.exten)) {
            calltype = 'InboundExtension';
            fromnumber = data.calleridnum;
            tonumber = data.destcalleridnum;
            extension = data.destcalleridnum;
            queue = (arrQueue.hasOwnProperty(data.linkedid)) ? arrQueue[data.linkedid]['queue'] : null;
            // did = (arrQueue.hasOwnProperty(data.linkedid))?arrQueue[data.linkedid]['did']:null;
            did = (arrDid.hasOwnProperty(data.destlinkedid)) ? arrDid[data.destlinkedid] : null;
            agentId = data.destexten;
            flag = true;
        }
        else if (data.context == 'macro-dialout-trunk' && data.destexten != 's' && (data.destexten == data.connectedlinenum || data.destexten == data.destcalleridnum)) {
            // console.log(data);
            calltype = 'OutboundExtension';
            // tonumber = data.connectedlinenum;
            tonumber = data.destexten;
            fromnumber = checkExtension(data.channel);
            extension = fromnumber;
            did = data.calleridnum;
            agentId = (data.accountcode != '') ? data.accountcode : null;
            queue = null;
            flag = true;
        }
        let index = false;
        if (flag && calltype != '') {
            // console.log('ok');
            if (!arrDialState.hasOwnProperty(data.uniqueid)) {
                arrDialState[data.uniqueid] = {
                    fromnumber: fromnumber,
                    tonumber: tonumber,
                    extension: extension,
                    calltype: calltype,
                    channel: data.channel,
                    destchannel: data.destchannel,
                    starttime: getTimeFormat(new Date()),
                    status: null,
                    queue: queue,
                    did: did,
                    agentId: agentId,
                    transfer: null,
                    callrefid: data.uniqueid,
                    uniqueid: data.uniqueid,
                    destlinkedid: data.destlinkedid,
                    destuniqueid: data.destuniqueid,
                    // secret:webhook_select['secret'],
                }
                makeCallEvent('ringing', data.uniqueid);
                for (e in arrWebhook) {
                    if (arrWebhook[e]['extensions'].indexOf(extension) > -1) {
                        index = true;
                        webhook_select = arrWebhook[e];
                        break;
                    }
                }
            }
            else {
                //truong hop ringgroup
                if (calltype == 'InboundExtension' && arrDialState[data.uniqueid]['extension'] != extension && data.context == 'macro-dial') {
                    let params = {
                        object: 'call',
                        event: 'hangup',
                        value: {}
                    }
                    params.value = JSON.parse(JSON.stringify(arrDialState[data.uniqueid]));
                    params.value.endtime = getTimeFormat(new Date());
                    params.value.duration = getDurationTime(getTimeFormat(new Date()), params.value.starttime);
                    params.value.billsec = 0;
                    delete params.value.webhookurl;
                    delete params.value.recordingurl;
                    let url = arrDialState[data.uniqueid]['webhookurl'];
                    sendPostRequestv2(url, params);
                    setTimeout(() => {
                        let params_clone = JSON.parse(JSON.stringify(params));
                        params_clone.event = 'misscall';
                        params_clone.value.recordingurl = '';
                        sendPostRequestv2(url, params_clone);
                    }, 1000);

                    arrDialState[data.uniqueid]['tonumber'] = extension;
                    arrDialState[data.uniqueid]['extension'] = extension;
                    arrDialState[data.uniqueid]['starttime'] = getTimeFormat(new Date());
                    arrDialState[data.uniqueid]['channel'] = data.channel;
                    arrDialState[data.uniqueid]['destchannel'] = data.destchannel;
                    makeCallEventv2('ringing', data.uniqueid)
                }
            }
        }
        if (index) {
            if (arrDialState.hasOwnProperty(data.uniqueid)) {
                if (webhook_select['webhook_type']['callcenter'] == "default") {
                    if (arrDialState.hasOwnProperty(data.uniqueid)) {
                        arrDialState[data.uniqueid].recordingurl = webhook_select['recording_url'];
                        arrDialState[data.uniqueid].webhookurl = webhook_select['webhook_url']['callcenter'];
                        if (webhook_select['webhook_custom_var'] != null) {
                            let custom_var = JSON.parse(webhook_select['webhook_custom_var']);
                            for (let i = 0; i < custom_var.length; i++) {
                                arrDialState[data.uniqueid][custom_var[i]['key']] = custom_var[i]['value'];
                            }
                        }
                        makeCallEventv2('ringing', data.uniqueid);
                    }
                }
                else if (webhook_select['webhook_type']['callcenter'] == "custom") {
                    // console.log('_________EXTERNAL___________',extension);
                    let method = "";
                    let config = "";
                    let calltype2 = (calltype == "OutboundExtension") ? 'outbound' : 'inbound';
                    let phone = (calltype == "OutboundExtension") ? tonumber : fromnumber;
                    if (webhook_select['webhook_external']['callcenter'][calltype2]) {

                        // let recordingurl = webhook_select['recording_url'];
                        url_ringing = webhook_select['webhook_external']['callcenter'][calltype2]['link'];
                        method = webhook_select['webhook_external']['callcenter'][calltype2]['method'];
                        config = webhook_select['webhook_external']['callcenter']['config'];
                        if (method == 'GET') {
                            url_ringing += '?';
                            Object.keys(config).forEach(e => {
                                if (config[e]['in'].indexOf(calltype2) > -1) {
                                    if (e == 'extension') {
                                        option.push(config[e].alias + '=' + extension);
                                    }
                                    else if (e == 'phone') {
                                        option.push(config[e].alias + "=" + phone);
                                    }
                                    else if (e == 'callid') {
                                        option.push(config[e].alias + "=" + data.uniqueid);
                                    }
                                    else {
                                        option.push(config[e].alias + "=" + config[e].value);
                                    }
                                }
                            });

                            option = option.join('&');
                            url_ringing += option;
                        }
                    }
                    if (url_ringing != "" && method != "") {
                        sendGetRequest(url_ringing, method);
                        if (arrDialState.hasOwnProperty(data.uniqueid)) {
                            arrDialState[data.uniqueid] = {
                                extension: extension,
                                phone: phone,
                                calltype: calltype,
                                uniqueid: data.uniqueid,
                                linkedid: data.linkedid,
                                recordingurl: webhook_select['recording_url'],
                                webhookurl: 'external',
                                webhookselect: webhook_select
                            }
                        }

                    }
                }
            }

        }

    }
});
ami.on('dialend', function (data) {
    if (arrDialState.hasOwnProperty(data.uniqueid)) {
        arrDialState[data.uniqueid]['status'] = data.dialstatus.toLowerCase();
        if (arrDialState[data.uniqueid]['transfer']) {
            if (data.dialstatus.toLowerCase() == 'answer') {
                // console.log('Case Blind Transfer');
                // console.log(arrDialState);
                makeCallEvent('answered', data.destuniqueid);
                makeCallEventv2('answered', data.destuniqueid);
            }
        }
        else {
            if (data.dialstatus.toLowerCase() == 'answer') {
                makeCallEvent('answered', data.uniqueid);
                makeCallEventv2('answered', data.uniqueid);
            } else {
                let status = data.dialstatus.toLowerCase();
                switch (status) {
                    case 'busy':
                        let duration = getDurationTime(getTimeFormat(new Date()), arrDialState[data.uniqueid]['starttime']);
                        if (parseInt(duration) >= 45) {
                            arrDialState[data.uniqueid]['status'] = 'noanswer';
                        } else {
                            arrDialState[data.uniqueid]['status'] = 'reject';
                        }
                        // console.log('Customer reject or noanswer');
                        break;
                    case 'cancel':
                        // console.log('Agent cancel call'); /// state = busy
                        arrDialState[data.uniqueid]['status'] = 'busy';
                        break;
                }
            }
        }
    } else if (arrDialState.hasOwnProperty(data.destuniqueid)) { // make blind transfer answer by agent 2
        if (data.dialstatus.toLowerCase() == 'answer' && flagEvent.hasOwnProperty(data.destuniqueid)) {
            console.log('Case Blind Transfer');
            makeCallEvent('answered', data.destuniqueid);
            makeCallEventv2('answered', data.destuniqueid);
            setTimeout(() => {
                delete flagEvent[data.destuniqueid];
            }, 1000)

        }
    }
    else {

        if (typeof data.linkedid != 'undefined') {
            if (arrCallError.hasOwnProperty(data.linkedid)) {
                let status = data.dialstatus.toLowerCase();
                switch (status) {
                    case 'busy':
                        if (data.destcontext == 'from-trunk') {//reject
                            // console.log('Customer Busy');
                            arrCallError[data.linkedid]['code'] = 'busy';
                            arrCallError[data.linkedid]['message'] = 'Dialed number is busy';
                        } else {//customer in another call
                            // console.log('Agent Reject Click2Call');
                            arrCallError[data.linkedid]['code'] = 'reject';
                            arrCallError[data.linkedid]['message'] = 'Please accept action to make outbound call';
                        }
                        makeCallError(arrCallError[data.linkedid]);
                        break;
                    case 'cancel': // timeout accept click2call
                        // console.log('Agent TimeOut Click2Call');
                        arrCallError[data.linkedid]['code'] = 'noanswer';
                        arrCallError[data.linkedid]['message'] = 'Please accept action to make outbound call';
                        makeCallError(arrCallError[data.linkedid]);
                        break;
                }
            }
        }
    }
})
var arrHangUpCall = [];
ami.on('hangup', function (data) {
    // console.log(data);
    if (arrDialState.hasOwnProperty(data.uniqueid)) {
        makeCallEvent('hangup', data.uniqueid);
        makeCallEventv2('hangup', data.uniqueid);
        if (arrDialState[data.uniqueid]['webhookurl'] != 'external') {
            setTimeout(function () {
                if (arrCompleteCall.hasOwnProperty(data.uniqueid)) {
                    makeCallEvent('cdr', data.uniqueid);
                    makeCallEventv2('cdr', data.uniqueid);
                }
            }, 1000);
        }
        else {
            let calltype = "hangup";
            let option = [];
            let webhook_select = arrDialState[data.uniqueid]['webhookselect'];
            let url = webhook_select['webhook_external']['callcenter'][calltype]['link'];
            let method = webhook_select['webhook_external']['callcenter'][calltype]['method'];
            let config = webhook_select['webhook_external']['callcenter']['config'];
            if (method == 'GET') {
                url += '?';
                Object.keys(config).forEach(e => {
                    if (config[e]['in'].indexOf(calltype) > -1) {
                        if (e == 'callid') {
                            option.push(config[e].alias + "=" + data.uniqueid);
                        }
                        else {
                            option.push(config[e].alias + "=" + config[e].value);
                        }
                    }
                });

                option = option.join('&');
                url += option;
                if (url != "") {
                    console.log('--- Hangup: ' + getTimeFormat(new Date()) + ' - > ' + arrDialState[data.uniqueid]['extension'] + ' ' + arrDialState[data.uniqueid]['calltype'] + ' ' + arrDialState[data.uniqueid]['phone'] + ' ---');
                    sendGetRequest(url, method);
                    setTimeout(function () {
                        pushCallLog(webhook_select, data.uniqueid);
                    }, 2000);
                }
            }
        }

    }
    // xu ly abandon
    if (arrAbadon.hasOwnProperty(data.linkedid) && arrAbadon[data.linkedid].is_send == false) {
        arrAbadon[data.linkedid].is_send = true;
        postWebhook(arrAbadon[data.linkedid].url, arrAbadon[data.linkedid].params, function (err, body) {
            if (err) return;
            console.log(getTimeFormat(new Date()), 'SEND EVENT ABANDON SUCCESS');
            console.log(JSON.stringify(body));
            delete arrAbadon[data.linkedid];
        })
    }
});
var arrRecordingFile = [];
var arrCompleteCall = [];
var arrDidNew = [];
ami.on('managerevent', function (data) {
    if (data.event == "VarSet" && typeof data.variable != 'undefined') {
        // console.log(typeof (data.variable));
        if (typeof (data.variable) === 'object') {
            if (data.variable.hasOwnProperty('__from_did') && data.value.length > 7) {
                if (!arrDidNew.hasOwnProperty(data.linkedid)) {
                    arrDidNew[data.linkedid] = data.value;
                }
            }
        }
        // console.log(data);
    }
    if (data.event == "SoftHangupRequest") {
        if (data.exten.length < 5 && data.connectedlinenum == '<unknown>' && data.connectedlinename == '<unknown>') {
            let ext = data.exten, webhook_select = '', index = false;
            for (e in arrWebhook) {
                if (arrWebhook[e]['extensions'].indexOf(ext) > -1 && arrWebhook[e]['webhook_info'] && arrWebhook[e]['webhook_info']['call'] && arrWebhook[e]['webhook_info']['call'].indexOf('phonebridge') > -1) {
                    index = true;
                    webhook_select = arrWebhook[e];
                    break;
                }
            }
            if (index && webhook_select != '') {
                let params = {
                    object: 'call',
                    event: 'hangup',
                    value: {
                        status: 'noanswer',
                        code: 'noanswer',
                        message: 'Extension ' + ext + ' not available for inbound call',
                        extension: ext,
                        calltype: 'InboundExtension',
                        starttime: getTimeFormat(new Date()),
                        callrefid: data.uniqueid,
                        fromnumber: data.calleridnum,
                        tonumber: ext
                    }
                }
                // console.log(params);
                sendPostRequestv2(webhook_select['webhook_url']['callcenter'], params);
            }
        }
    }
    if (data.event == "Cdr") {
        // console.log(data);
        if (arrDidNew.hasOwnProperty(data.uniqueid)) delete arrDidNew[data.uniqueid];
        if (arrDialState.hasOwnProperty(data.uniqueid)) {
            arrCompleteCall[data.uniqueid] = data;
        }
    }
    //lấy file ghi âm 
    if (data.event == 'Newexten' && (data.application == 'AGI' || data.application == 'MixMonitor') && (data.appdata).match('.WAV')) {
        // console.log(data);
        let curContext = data.context, curAppData = data.appdata,
            extChannel = data.channel, checkExt = '';
        recordingFile = '',
            resCallInfo = { src: '', dst: '', call_type: '', recordingfile: '', uniqueid: '', linkedid: '' };

        if (extChannel != '') {
            if (extChannel.match('SIP/') != null) {
                checkExt = extChannel.substring(extChannel.lastIndexOf("SIP/") + 4, extChannel.lastIndexOf("-"));
            } else if (extChannel.match('PJSIP/') != null) {
                checkExt = extChannel.substring(extChannel.lastIndexOf("PJSIP/") + 6, extChannel.lastIndexOf("-"));
            } else if (extChannel.match('Local/') != null) {
                checkExt = extChannel.substring(extChannel.lastIndexOf("Local/") + 6, extChannel.lastIndexOf("@"));
            }
        }
        switch (curContext) {
            case 'sub-record-check': // transfer
                // console.log(data);
                resCallInfo.call_type = 'in';
                resCallInfo.src = data.calleridnum;
                resCallInfo.dst = checkExt;
                recordingFile = (curAppData).split(',')[0];
                resCallInfo.uniqueid = data.uniqueid;
                resCallInfo.linkedid = data.linkedid;
                break;
            case 'agentqueue':          //inbound
                resCallInfo.call_type = 'in';
                resCallInfo.src = data.calleridnum;
                resCallInfo.dst = checkExt;
                recordingFile = (curAppData).split(',')[0];
                resCallInfo.uniqueid = data.uniqueid;
                resCallInfo.linkedid = data.linkedid;
                break;

            case 'macro-hangupcall':    //outbound
                resCallInfo.call_type = 'out';
                resCallInfo.src = checkExt;
                resCallInfo.dst = data.connectedlinenum;
                recordingFile = (curAppData).split(',')[2];
                resCallInfo.uniqueid = data.uniqueid;
                resCallInfo.linkedid = data.linkedid;
                break;
        }
        recordingFile = recordingFile.replace('data/callrecording/', '');
        recordingFile = recordingFile.replace('var/spool/asterisk/monitor/', '');
        if (recordingFile != '') {
            resCallInfo.recordingfile = recordingFile;
            if (arrRecordingFile.hasOwnProperty(resCallInfo.linkedid)) {
                arrRecordingFile[resCallInfo.uniqueid] = resCallInfo;
            }
            else {
                arrRecordingFile[resCallInfo.linkedid] = resCallInfo;
            }
        }
    }
    //lấy trạng thái agent
    if (data.event == 'DeviceStateChange') {
        let ext = data.device.split('/');
        ext = ext[ext.length - 1];
        let webhookselect = false;
        for (let key in arrWebhook) {
            if (arrWebhook[key].extensions.indexOf(ext) > -1) {
                webhookselect = arrWebhook[key];
            }
        }
        if (webhookselect != false) {
            if (webhookselect['webhook_url'] && webhookselect['webhook_url']['callcenter'] && webhookselect['webhook_info'] && webhookselect['webhook_info'].hasOwnProperty('call') && webhookselect['webhook_info']['call'].indexOf('extstatus') > -1) {
                let paramsres = {
                    extension: ext,
                    status: data.state.toLowerCase(),
                    code: 200,
                }
                let obj = {
                    object: 'call',
                    event: 'AgentStatus',
                    value: paramsres

                }
                if (webhookselect['webhook_info'] && webhookselect['webhook_info']['call'] && webhookselect['webhook_info']['call'].indexOf("extstatus") > -1) {
                    sendPostRequestv2(webhookselect['webhook_url']['callcenter'], obj)
                }
            }
        }
    }
    if (data.event.toUpperCase() == 'ATTENDEDTRANSFER') {
        if (arrDialState.hasOwnProperty(data.transfertargetuniqueid)) {
            arrDialState[data.transfertargetuniqueid]['channel'] = data.transfereechannel;
            arrDialState[data.transfertargetuniqueid]['destchannel'] = data.transfertargetchannel;
            arrDialState[data.transfertargetuniqueid]['transfer'] = true;
            arrDialState[data.transfertargetuniqueid]['calltype'] = 'InboundExtension',
                arrDialState[data.transfertargetuniqueid]['fromnumber'] = data.origtransfererconnectedlinenum;
            arrDialState[data.transfertargetuniqueid]['extension'] = data.transfertargetcalleridnum;
            arrDialState[data.transfertargetuniqueid]['starttime'] = getTimeFormat(new Date());
            makeCallEvent('hangup', data.transfereeuniqueid); // make agent A hangup call
            makeCallEvent('ringing', data.transfertargetuniqueid);  // make ringing attend transfer by agent B
            setTimeout(function () {
                makeCallEvent('answered', data.transfertargetuniqueid);
                if (arrRecordingFile.hasOwnProperty(data.transfereeuniqueid)) {
                    arrDialState[data.transfereeuniqueid]['status'] = 'answered';
                    arrCompleteCall[data.transfereeuniqueid] = {
                        duration: getDurationTime(getTimeFormat(new Date()), arrDialState[data.transfereeuniqueid]['starttime']),
                        billableseconds: getDurationTime(getTimeFormat(new Date()), arrDialState[data.transfereeuniqueid]['answertime']),
                    }
                    makeCallEvent('cdr', data.transfereeuniqueid); // make attend transfer by agent A completed call
                    arrRecordingFile[data.transfertargetuniqueid] = arrRecordingFile[data.transfereeuniqueid];

                }
            }, 1000);
        }
    }

    if (data.event == 'AgentComplete') {
        Object.keys(arrDialState).forEach(callid => {
            if (typeof arrDialState[callid].destlinkedid != 'undefined' && arrDialState[callid].destlinkedid == data.destlinkedid) {
                console.log('VAO DAY')
                let hangupcause = (data.reason == 'caller') ? 'COMPLETE_CALLER' : 'COMPLETE_AGENT';
                arrDialState[callid]['hangupcause'] = hangupcause;
                console.log('SET HANG UP CAUSE');
            }
        })
    }

});
function checkPostRequest(params) {
    let flag = false;
    let webhook_select = false;
    for (e in arrWebhook) {
        if (arrWebhook[e]['extensions'].indexOf(params.value.extension) > -1) {
            index = true;
            webhook_select = arrWebhook[e];
            break;
        }
    }
    if (webhook_select != false) {
        // console.log(params);
        if (webhook_select['webhook_type']['callcenter'] == "default") {
            if (webhook_select['webhook_info'].hasOwnProperty(params.object)) {
                let type = '';
                if (['ringing', 'hangup', 'answered', 'completed', 'misscall'].indexOf(params.event) > -1) {
                    if (params.value.calltype == 'InboundExtension') {
                        type = params.event + '_in';
                    } else if (params.value.calltype == 'OutboundExtension') {
                        type = params.event + '_out';
                    }
                } else if (params.event == 'AgentStatus') type = 'extstatus';

                if (webhook_select['webhook_info'][params.object].indexOf(type) > -1) {
                    flag = true;
                }
            }
        }
    }
    return flag;
}
function sendPostRequestv2(url = '', params) {
    let check = checkPostRequest(params);
    if (!check) return;

    params.value.connector_server = process.env.AMI_ALIAS || 'voice_server_1';
    if (params.event != 'AgentStatus') {
        // params.value.connector_server = 'voice_server_8';
        if (params.value.fromnumber.length < 5 && params.value.tonumber.length < 5) {
        } else {
            console.log('--- ' + params.event + ' : ' + getTimeFormat(new Date()) + ' - > ' + params.value.fromnumber + ' ' + params.value.calltype + ' ' + params.value.tonumber);
            postWebhook(url, params, function (err, body) {
                if (err) return;
                if (params.event == 'completed' || params.event == 'misscall') {
                    if (arrDialState.hasOwnProperty(params.value.callrefid)) delete arrDialState[params.value.callrefid];
                    if (arrQueue.hasOwnProperty(params.value.callrefid)) delete arrQueue[params.value.callrefid];
                    if (flagEvent.hasOwnProperty(params.value.callrefid)) delete flagEvent[params.value.callrefid];
                }
                console.log(body);
            })
        }
    }
    else {
        postWebhook(url, params, function (err, body) {
            if (!err) console.log(body);
        })
    }

}

function checkPhoneNumber(inputtxt) {
    var phoneno = /(09|08[1|2|3|4|5|8|6|9]|02[4|8]|03[2|3|4|5|6|7|8|9]|05[6|8|9]|07[0|9|7|6|8])+([0-9]{7})/g;
    if (typeof (inputtxt) != 'undefined' && inputtxt != null && inputtxt != "" && inputtxt.match(phoneno)) {
        return true;
    }
    else {
        return false;
    }
}
function getDurationTime(endTime, startTime) {
    let t1 = new Date(endTime);
    let t2 = new Date(startTime);
    let diff = (t1.getTime() - t2.getTime()) / 1000;
    return diff;
}

function debug(...logData) {
    console.log('==> DEBUG ', formatDate(), logData);
}
function formatDate(curDate = '') {
    if (curDate)
        return moment(curDate).format('YYYY-MM-DD HH:mm:ss');
    return moment().format('YYYY-MM-DD HH:mm:ss');
}
/** Items of a blacklist request, or null when one of them cannot be placed in a PBX command */
function blacklistItems(body, isValid) {
    const items = body && body.data;
    return Array.isArray(items) && items.length > 0 && items.every(item => item && isValid(item)) ? items : null;
}
function actionAddBlacklist(req) {
    let data = blacklistItems(req, item => isPhone(item.caller) && isReason(item.reason));
    console.log(data);
    if (data === null) return { code: 400, message: 'caller or reason not valid' };
    for (let i = 0; i < data.length; i++) {
        let caller = data[i]['caller'], msg = data[i]['reason'];
        let cmdBlacklist = {
            'action': 'command',
            'command': 'database put blacklist ' + caller + ' "' + msg + '"'
        }
        ami.action(cmdBlacklist, function (err, rq) {
            if (err) {
                console.log('Error add', caller, 'into Blacklist');
                console.log(err);
            } else {
                if (rq.response == 'Error') {
                    console.log('Error add', caller, 'into Blacklist');
                    console.log(rq.response);
                } else {
                    console.log('Success add', caller, 'into Blacklist');
                }
            }
        })
    }
    return { code: 200, message: 'add black list success' };
}

function actionRemoveBlacklist(req) {
    let data = blacklistItems(req, item => isPhone(item.caller));
    if (data === null) return { code: 400, message: 'caller not valid' };
    for (let i = 0; i < data.length; i++) {
        let caller = data[i]['caller'];
        let cmdBlacklist = {
            'action': 'command',
            'command': 'database del blacklist ' + caller
        }
        ami.action(cmdBlacklist, function (err, rq) {
            if (err) {
                console.log('Error remove', caller, 'into Blacklist');
                console.log(err);
            } else {
                if (rq.response == 'Error') {
                    console.log('Error remove', caller, 'into Blacklist');
                    console.log(rq.response);
                } else {
                    console.log('Success remove', caller, 'into Blacklist');
                }
            }
        })
    }
    return { code: 200, message: 'remove black list success' };
}
// Must stay last: answers every route not declared above
app.use(refuseUnknownRoute);
