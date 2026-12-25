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
var bodyParser = require('body-parser');
app.use(bodyParser.json()); // support json encoded bodies
app.use(bodyParser.urlencoded({ extended: true }));
app.use(function (err, req, res, next) {
    if (err) console.log(err);
    next();
});
app.get('/', function (req, res) {
    console.log('Home');
    res.send("Socket connected");
});

//SOCKET IO
var arrRoom = new Array(), arrWebhook = new Array(), arrToken = {}, flagEvent = [];
var arrAbadon = [];
var arrDialState = [];
var arrQueueEvent = [];
// allowEIO3: the Freshdesk app still loads the socket.io 2.x browser client
var io = require('socket.io')(server, { allowEIO3: true });
// var io = require('socket.io').listen(server,{pingTimeout:7000});

//AMI 

var ami = new require('asterisk-manager')(ami_port, ami_host, ami_user, ami_pass, true);

ami.keepConnected();
ami.on('error', function (err) {
    console.log(err);
    throw err;
});
app.post('/addBlacklist', function (req, res) {
    let data = req.body;
    res.send(actionAddBlacklist(data));
})
app.post('/removeBlacklist', function (req, res) {
    let data = req.body;
    res.send(actionRemoveBlacklist(data));
})
app.post('/addMemberToQueue', function (req, res) {
    let data = req.body;
    if ((!data.queue && !data.extension) || (data.queue == "" || data.extension == "")) {
        res.send({ "code": 500, "data": [], "result": "queue and extension cannot null " });
    }
    let penalty = 0;
    if (data.penalty || data.penalty != "") {
        penalty = data.penalty;
    }

    let agentId = (typeof data.agentId != 'undefined') ? data.agentId : '00' + data.extension;
    // let agentId = '00'+data.extension

    let addQueueMember = {
        "action": "QueueAdd",
        "queue": data.queue,
        "interface": "Local/" + agentId + "@agentqueue/n",
        "membername": agentId,
        "stateinterface": 'hint:' + data.extension + "@ext-local"
    }
    // console.log(addQueueMember);
    ami.action(addQueueMember, function (err, rq) {
        if (err) {
            console.log(getTimeFormat(new Date()) + ' | Error Step 1 LoginQueue ' + data.queue);
            console.log(err);
            console.log('--------------------------------------');
            res.send({ "code": 400, "data": data, "result": err });
        } else {
            if (rq.response == "Success") {
                console.log(getTimeFormat(new Date()) + ' | Success Step 1 LoginQueue ' + data.queue);
                console.log(rq);
                console.log('--------------------------------------');
                let actionQueueLog = {
                    "action": "queuelog",
                    "interface": "Local/" + agentId + "@agentqueue/n",
                    "queue": data.queue,
                    "event": 'AGENTLOGIN',
                    "message": data.extension
                }
                // console.log(actionQueueLog);
                ami.action(actionQueueLog, function (err2, rq2) {
                    // console.log('queuelog', rq2);
                    if (err2) {
                        console.log(getTimeFormat(new Date()) + ' | Error Step 2 LoginQueue ' + data.queue);
                        console.log(err2);
                        console.log('--------------------------------------');
                        res.send({ "code": 400, "data": data, "result": err2 });
                    }
                    else {
                        if (rq2.response == "Success") {
                            console.log(getTimeFormat(new Date()) + ' | Success Step 2 LoginQueue ' + data.queue);
                            console.log(rq2);
                            console.log('--------------------------------------');
                            let command = {
                                "action": 'command',
                                "command": 'DATABASE PUT agentqueue ' + agentId + ' SIP/' + data.extension
                            }
                            // console.log(command);
                            ami.action(command, function (err3, rq3) {
                                // console.log('command', rq3);
                                if (err3) {
                                    console.log(getTimeFormat(new Date()) + ' | Error Step 3 LoginQueue ' + data.queue);
                                    console.log(err3);
                                    console.log('--------------------------------------');
                                    res.send({ "code": 400, "data": data, "result": err3 });
                                }
                                else {
                                    if (rq3.response == "Success") {
                                        console.log(getTimeFormat(new Date()) + ' | Success Step 3 LoginQueue ' + data.queue);
                                        console.log(rq3);
                                        console.log('--------------------------------------');
                                        console.log('*** ' + getTimeFormat(new Date()) + ' | Action: Login ' + agentId + ' - Queue ' + data.queue);
                                        res.send({ "code": 200, "data": data, "result": rq3 });
                                    }
                                    else {
                                        console.log(getTimeFormat(new Date()) + ' | Failed Step 3 LoginQueue ' + data.queue);
                                        console.log(rq3);
                                        console.log('--------------------------------------');
                                        res.send({ "code": 400, "data": data, "result": rq3 });
                                    }
                                }

                            })
                        } else {
                            console.log(getTimeFormat(new Date()) + ' | Failed Step 2 LoginQueue ' + data.queue);
                            console.log(rq2);
                            console.log('--------------------------------------');
                            res.send({ "code": 400, "data": data, "result": rq2 });
                        }
                    }

                })
            }
            else {
                console.log(getTimeFormat(new Date()) + ' | Failed Step 1 Login Queue ' + data.queue);
                console.log(rq);
                console.log('--------------------------------------');
                res.send({ "code": 400, "data": data, "result": rq });
            }
        }

    })

})
// pause agent in queue
app.post('/pauseQueueAgent', function (req, res) {
    let data = req.body;
    if (!data.extension || data.extension == null || data.extension.trim() == "" || !data.queue || data.queue == null || data.queue.trim() == "") {
        res.send({ "code": 400, "message": "extension and queue cannot null" });
    }
    else {
        if (!data.paused) {
            data.paused = false;
        }
        let agentId = (typeof data.agentId != 'undefined') ? data.agentId : '00' + data.extension;
        // let agentId = '00'+data.extension
        let pauseAgent = {
            "Action": "QueuePause",
            "Paused": data.paused,
            "Queue": data.queue,
            "interface": "Local/" + agentId + "@agentqueue/n",
            "membername": agentId,
            "stateinterface": 'hint:' + data.extension + "@ext-local"
        }
        if (data.reason) {
            pauseAgent['Reason'] = data.reason;
        }
        // console.log(pauseAgent);
        ami.action(pauseAgent, function (err, rq) {
            if (err) {
                console.log(getTimeFormat(new Date()) + ' | Error Step 1 PauseQueue ' + data.queue);
                console.log(err);
                console.log('--------------------------------------');
                res.send({ "code": 400, "data": data, "result": err });
            }
            else {
                if (rq.response == 'Success') {
                    console.log(getTimeFormat(new Date()) + ' | Success Step 1 PauseQueue ' + data.queue);
                    console.log(rq);
                    console.log('--------------------------------------');
                    console.log('*** ' + getTimeFormat(new Date()) + ' | Action: Pause ' + agentId + ' - Queue ' + data.queue + ' - Reason: ' + data.reason);
                    res.send({ "code": 200, "message": "update success" });
                }
                else {
                    // console.log(rq);
                    console.log(getTimeFormat(new Date()) + ' | Failed Step 1 PauseQueue ' + data.queue);
                    console.log(rq);
                    console.log('--------------------------------------');
                    res.send({ "code": 400, "message": "lỗi hệ thống", "result": rq });
                }
            }

        })
    }
})
// api remove Member  in queue
app.post('/removeMemberInQueue', function (req, res) {
    let data = req.body;
    if ((!data.queue && !data.extension) || (data.queue == "" || data.extension == "")) {
        res.send({ "code": 500, "data": [], "result": "queue and extension cannot null " });
    }
    let agentId = (typeof data.agentId != 'undefined') ? data.agentId : '00' + data.extension;
    // let agentId = '00'+data.extension
    let removeQueueMember = {
        "action": "QueueRemove",
        "queue": data.queue,
        "interface": "Local/" + agentId + "@agentqueue/n"
    }
    // console.log9
    ami.action(removeQueueMember, async function (err, rq) {
        if (err) {
            console.log(getTimeFormat(new Date()) + ' | Error Step 1 LogoutQueue ' + data.queue);
            console.log(err);
            console.log('--------------------------------------');
            // console.log({ "code": 400, "data": data, "result": err });
            res.send({ "code": 400, "data": data, "result": err });
        } else {
            if (rq.response == 'Success') {
                console.log(getTimeFormat(new Date()) + ' | Success Step 1 LogoutQueue ' + data.queue);
                console.log(rq);
                console.log('--------------------------------------');
                let command = {
                    "action": "command",
                    "command": 'queue show'
                }
                ami.action(command, async function (err2, res2) {
                    let arr = res2.output, hint = 'hint:' + data.extension + '@ext-local', flag = false;
                    // console.log(hint);
                    let check = await find(arr, hint);
                    if (parseInt(check.length + 1) <= 1) {
                        flag = true;
                        console.log(getTimeFormat(new Date()) + ' | Agent is logging in 1 queue ----> DEL');
                    }
                    if (flag) {
                        let command2 = {
                            "action": "command",
                            "command": 'DATABASE DEL agentqueue ' + agentId
                        }
                        ami.action(command2, async function (err3, rq3) {
                            if (err3) {
                                console.log(getTimeFormat(new Date()) + ' | Error Step 2 LogoutQueue ' + data.queue);
                                console.log(err3);
                                console.log('--------------------------------------');
                                res.send({ "code": 400, "data": data, "result": err3 });
                            } else {
                                if (rq3.response == 'Success') {
                                    console.log(getTimeFormat(new Date()) + ' | Success Step 2 LogoutQueue ' + data.queue);
                                    console.log(rq3);
                                    console.log('--------------------------------------');
                                    console.log('*** ' + getTimeFormat(new Date()) + ' | Action: Logout ' + agentId + ' - Queue ' + data.queue);
                                    res.send({ "code": 200, "data": data, "result": rq3 });
                                    // console.log({ "code": 200, "data": data, "result": rq3 });
                                } else {
                                    console.log(getTimeFormat(new Date()) + ' | Failed Step 2 LogoutQueue ' + data.queue);
                                    console.log(rq3);
                                    console.log('--------------------------------------');
                                    res.send({ "code": 400, "data": data, "result": rq3 });
                                    // console.log({ "code": 400, "data": data, "result": rq3 });
                                }
                            }
                        })
                    }
                    else {
                        console.log('*** ' + getTimeFormat(new Date()) + ' | Action: Logout ' + agentId + ' - Queue ' + data.queue);
                        res.send({ "code": 200, "data": data, "result": rq });
                        // console.log({ "code": 200, "data": data, "result": rq });
                    }
                })
            }
            else {
                console.log(getTimeFormat(new Date()) + ' | Failed Step 1 LogoutQueue ' + data.queue);
                console.log(rq);
                console.log('--------------------------------------');
                // console.log({ "code": 400, "data": data, "result": rq });
                res.send({ "code": 400, "data": data, "result": rq });
            }
        }
    })
    // console.log('--------------------------------------');
})
async function find(items, text) {
    return Object.keys(items).filter(function (item) {
        return (items[item].indexOf(text) > -1);
    });
}
app.post('/queueStatus', function (req, res) {
    let data = req.body;
    if (data && data.queue != "") {
        let arrQueue = data.queue.split(',');
        let rs = {};
        arrQueue.forEach(queue => {
            let command = {
                'action': 'QueueStatus',
                'queue': queue
            }
            ami.action(command, function (err, rq) {
                rs[queue] = rq;
            })
        })
        setTimeout(() => {
            res.send({ "code": 200, "data": data, "result": rs });
        }, 1000)
    }
})

app.get('/restartWebhook', function (req, res) {
    let data = req.query;
    if (data && typeof (data.secret) && data.secret != null && data.secret != "") {
        let sql = "select * from groups where secret = '" + data.secret + "'";
        connDB = mysql.createConnection({
            host: db_host,
            user: db_user,
            password: db_pass,
            database: db_database,
        });
        connDB.connect(function (err) {
            if (err) console.log('Error Connect DB', err);
            connDB.query(sql, function (err, rows, fields) {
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
var bodyParser = require('body-parser');
app.use(bodyParser.json()); // support json encoded bodies
app.use(bodyParser.urlencoded({ extended: true }));

var arrExtensionStatus = { "-1": 'extension_not_found', "0": 'idle', "1": 'in_Use', "2": 'busy', "4": 'unavailable', "8": 'ringing', "16": 'on_hold' };
app.post('/getstatus', function (req, res) {
    let extension = req.body.extension; let context = req.body.context;
    if (extension && typeof (extension) != "undefined" && extension != "") {
        let actiondata = {
            'action': 'ExtensionState',
            'exten': extension,
            // 'Context': context
            'context': 'ext-local'
        }
        // console.log(actiondata);
        ami.action(actiondata, function (err, response) {
            if (response.response == 'Error') {
                console.log('error')
                return;
            }
            let paramsres = {
                extension: extension,
                status: arrExtensionStatus[response.status],
                code: 200,
                statusNumber: response.status
            }
            // console.log(paramsres);
            res.send(paramsres)
        });
    }
    else {
        res.send({ code: '406', message: "params không hợp lệ" })
    }
})

//api transfer cuộc gọi
app.post('/transferCall', function (req, res) {
    let params = req.body;
    if (!params.extension || params.extension == null || params.extension.trim() == "") {
        res.send({ code: 500, message: "cannot transfer" })
        return;
    }
    if (!params.channel || params.channel == null || params.channel.trim() == "") {
        res.send({ code: 500, message: "cannot transfer" })
        return;
    }
    if (!params.destchannel || params.destchannel == null || params.destchannel.trim() == "") {
        res.send({ code: 500, message: "cannot transfer" })
        return;
    }
    let data = {
        "Action": "Redirect",
        "Context": "from-mitekitel",
        "Priority": 1
    };
    data = {
        "Action": "Bridge",
        "Channel1": "from-mitekitel",
        "Channel2": 1
    };
    if (params.type == 'inbound') {
        if (params.status == 'ringing') {
            data['Channel'] = params.channel;
            data['Exten'] = params.extension;
            data['Context'] = "ext-local";
            data['ExtraExten'] = params.extension;
            data['ExtraChannel'] = params.destchannel;
            data['ExtraContext'] = "from-internal";
            data['ExtraPriority'] = 1;
        }
        else if (params.status == 'answered') {
            data['Channel'] = params.channel;
            data['ExtraChannel'] = params.destchannel;
            data['Exten'] = params.extension;
            data['ExtraExten'] = params.channel;
            data['Context'] = "from-mitekitel";
            data['Context'] = "astercc-onhold";
            data['ExtraContext'] = "astercc-onhold";
            data['ExtraPriority'] = 2;
        }
    }
    else if (params.type == 'outbound') {
        if (params.status == 'ringing') {
        }
        else if (params.status == 'answered') {
        }
    }
    ami.action(data, function (err, rq) {
        if (err) {
            res.send({ code: 500, status: 'Error', message: rq.message });
        }
        else {
            if (rq.response == 'Error') {
                res.send({ code: 400, status: 'Error', message: "cannot transfer" });
            } else {
                res.send({ code: 200, status: 'Success', message: "transfer success" });
            }
        }
    })
})

//api mute cuộc gọi
app.post('/muteCall', function (req, res) {
    let params = req.body;
    if (!params.channel || params.channel == null || params.channel.trim() == "") {
        res.send({ code: 500, status: 'Error', message: "cannot transfer" })
        return;
    }
    let data = {
        "Action": "MuteAudio",
        "Channel": params.channel,
        "Direction": params.direction,
        "State": params.state
    }
    ami.action(data, function (err, rq) {
        if (err) {
            res.send({ code: 500, status: 'Error', message: err });
        }
        else {
            if (rq.response == 'Error') {
                res.send({ code: 500, status: 'Error', message: "cannot mute" });
            } else {
                res.send({ code: 200, status: 'Success', message: "mute success" });
            }
        }
    })
})

//api hangup call
app.post('/hangup', function (req, res) {
    let data = req.body;
    if (data && typeof (data.channel) != 'undefined') {
        let hangupInfo = {
            'action': 'hangup',
            'channel': data.channel
        };
        ami.action(hangupInfo, function (err, rq) {
            if (err) {
                res.send({ code: 500, status: 'Error', message: err });
            }
            else {
                if (rq.response == 'Success') {
                    res.send({ code: 200, status: 'Success', message: "hangup success" });
                }
                else {
                    res.send({ code: 400, status: 'Error', message: "channel not valid" });
                }
            }
        });
    }
    else {
        res.send({ code: 500, status: 'Error', message: "channel not valid" });
    }

})

//api hold cuộc gọi
app.post('/holdCall', function (req, res) {
    let params = req.body;
    let data = '';
    if (!params.channel || params.channel == null || params.channel.trim() == "" || typeof params.channel === 'undefined') {
        res.send({ code: 500, status: 'Error', message: "cannot transfer" });
        return;
    }
    if (!params.destchannel || params.destchannel == null || params.destchannel.trim() == "" || typeof params.destchannel === 'undefined') {
        res.send({ code: 500, status: 'Error', message: "cannot transfer" });
        return;
    }

    switch (params.type) {
        case 'hold':
            data = {
                "Action": "Redirect",
                "Channel": params.destchannel,
                // "ExtraChannel": params.destchannel,
                "Exten": 's',
                // "ExtraExten": 's',
                "Context": "astercc-onhold",
                // "ExtraContext" : "astercc-onhold",
                "Priority": 1
            }
            ami.action(data, function (err, rp) {
                res.send({ code: 200, status: 'Success', message: "Hold success!!!" });
            });
            break;
        case 'unhold':
            data = {
                "Action": "Bridge",
                "Channel1": params.channel,
                "Channel2": params.destchannel
            }
            ami.action(data, function (err, rp) {
                res.send({ code: 200, status: 'Success', message: "Unhold success!!!" });
            });
            break;
        default:
            res.send({ code: 500, status: 'Error', message: "cannot transfer" });
    }
})

// khởi tạo lại event cho PBX
app.post('/initCallEvent', function (req, res) {
    callActionInitUserConnect();
    res.send({ code: 200, message: "success" })
})

//api get extension in queue
app.post('/getExtensionInQueue', function (req, res) {
    let params = req.body;
    if (typeof (params.queue) == 'undefined' || (typeof (params.secret) == 'undefined' && typeof (params.id) == 'undefined') || params.queue.trim() == '' || params.secret == '') {
        res.send({
            'code': 400,
            'message': "Params not valid"
        })
    }
    else {
        let $sql = "SELECT g.secret, (SELECT GROUP_CONCAT(CONCAT_WS('##',gh.extensions, gh.queues) SEPARATOR '$$') FROM group_hotline gh WHERE gh.groupId = g.id AND gh.status='publish' AND gh.queues LIKE '%" + params.queue + "%') AS hl_exts_queues FROM groups g ";
        if (params.id) {
            if (params.id != '1') {
                $sql += "WHERE  g.id= '" + params.id + "' ";
            }
        }
        else {
            $sql += "WHERE  g.secret= '" + params.secret + "'";
        }
        $sql += " HAVING hl_exts_queues IS NOT NULL LIMIT 1";
        connDB = mysql.createConnection({
            host: db_host,
            user: db_user,
            password: db_pass,
            database: db_database,
        });
        connDB.connect(function (err) {
            if (err) console.log('Error Connect DB', err);
            connDB.query($sql, function (err, rows, fields) {
                if (err) {
                    console.log('Error Query DB', err);
                    res.send({ code: '200', 'data': [] })
                }
                if (rows.length > 0) {
                    let hl_exts_queues = rows[0].hl_exts_queues.split('$$');
                    let extTmp = [];
                    hl_exts_queues.forEach(function (hlInfo, indexHl) {
                        hlInfo = hlInfo.split('##');
                        extTmp = hlInfo[0].split(',');
                    });
                    let Command = {
                        'action': 'Command',
                        'Command': 'queue show ' + params.queue,
                    };
                    ami.action(Command, function (err, rq) {
                        if (res.response == 'Error') {
                            res.send({ code: '200', 'data': [] })
                        }
                        let arr = [];
                        let arrname = {};
                        for (let i = 0; i < rq.output.length; i++) {
                            let check = rq.output[i].match(/Local\/(.+)@from-queue/);
                            let checkagentname = rq.output[i].match(/(.+)\(Local/);
                            if (check != null && check.length > 1 && extTmp.indexOf(check[1]) > -1) {
                                // console.log(check)
                                arr.push(check[1].toString());
                                if (checkagentname != null && checkagentname.length > 1) {
                                    arrname[check[1].toString()] = checkagentname[1].trim();
                                }

                            }
                        }
                        res.send({ code: '200', 'data': arr, 'dataname': arrname })
                    });
                }
                else {
                    res.send({ code: '200', 'data': [] })
                }
                connDB.end(function (err) {
                    if (err) console.log('Error EndConnect DB', err);
                });

            });
        })


    }
})
// Listen for any/all AMI events.

// var arrInboundSurvey = [];

ami.on('coreshowchannel', function (data) {
    //console.log('coreshowchannel', data);
    var output = {
        'AccountCode': data.accountcode,
        'Channel': data.channel,
        'Actionid': data.actionid,
        'CallerIDNum': data.calleridnum,
        'ConnectedLineNum': data.connectedlinenum,
        'ChannelStateDesc': data.channelstatedesc,
        'Duration': data.duration,
        'UniqueId': data.uniqueid,
        'LinkedId': data.linkedid,
        'BridgeId': data.bridgeid,
        'Exten': data.exten, //Queue number
        'Application': data.application
    };
    if (arrDialState.hasOwnProperty(data.linkedid)) {
        output["DestChannel"] = arrDialState[data.linkedid].destchannel;
    }
    io.sockets.emit('showChannel', encodeDataToClient(output));

});
ami.on('queuememberpause', function (data) {
    let webhook_select = false;
    Object.keys(arrWebhook).forEach(e => {
        if (arrWebhook[e]['queues'].indexOf(data.queue) > -1) {
            if (arrWebhook[e]['webhook_info'] && arrWebhook[e]['webhook_info']['call'] && arrWebhook[e]['webhook_info']['call'].indexOf('QueueSummary') > -1 && arrWebhook[e]['webhook_url'] && arrWebhook[e]['webhook_url']['callcenter']) {
                webhook_select = arrWebhook[e];
            }
            return;
        }
    })
    let params = {
        event: "monitor3",
        value: data,
        Object: "call"
    }
    if (webhook_select != false) {
        let url = webhook_select['webhook_url']['callcenter'];
        params.value.connector_server = process.env.AMI_ALIAS;
        let requestpost = require('@cypress/request')
        let options = {
            method: 'post',
            body: params,
            json: true,
            url: url,
            rejectUnauthorized: false,
            headers: {
            }
        }
        requestpost(options, function (err, res, body) {
            if (err) {
                // console.log(getTimeFormat(new Date()) + ' | Error Post monitor3 ------')
                // console.log(err);
            } else {

            }
        })
    }
})
var listExtActivity = [];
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
ami.on('extensionstatus', function (data) {
    let curExt = data.exten, curState = data.statustext;
    if (!(curExt in listExtActivity)) {
        listExtActivity[curExt] = {
            lastState: curState,
            lastCallDate: null
        };
    } else if (listExtActivity[curExt]['lastState'] != 'Idle' && listExtActivity[curExt]['lastState'] != 'Unavailable' && curState == 'Idle') {
        listExtActivity[curExt] = {
            lastState: curState,
            lastCallDate: getTimeFormatSeconds()
        };
    }
    listExtActivity[curExt]['lastState'] = curState;
    var outputParams = {
        'Exten': data.exten,
        'StatusText': data.statustext,
        'Context': data.context,
        'Channel': data.hint.split(",")[0],
        'Status': data.status,
        'TimeAvailable': listExtActivity[curExt]['lastCallDate'] || null
    };
    var output = encodeDataToClient(outputParams);
    io.sockets.emit('deviceStatus', output);
});
ami.on('queuecallerjoin', function (data) {
    if (!arrQueueEvent.hasOwnProperty(data.linkedid)) {
        arrQueueEvent[data.linkedid] = {
            'entertime': getTimeFormat(new Date()),
            'ringnoanswer': [],
        }
    }
    emitData2('eventCallWaitingInQueuev2', data, 'queues', data.exten);
});
ami.on('queuecallerleave', function (data) {
    if (arrQueueEvent.hasOwnProperty(data.linkedid)) {
        delete arrQueueEvent[data.linkedid];
    }
    emitData2('eventCallWaitingOutQueuev2', data, 'queues', data.exten);
});
ami.on('agentconnect', function (data) {
    // console.log(data);
    emitData2('eventCallCusTalkingAgentInQueuev2', data, 'queues', data.queue);
});
ami.on('hangup', function (data) {
    var output = encodeDataToClient(data);
    io.sockets.emit('eventHangup', output);
})
ami.on('queuecallerabandon', function (data) {
    emitData2('eventMissCallInQueue', data, 'queues', data.queue);
});

ami.on('queuememberstatus', function (data) {
    // console.log(data);
    emitData2('eventQueueMemberStatus', data, 'queues', data.queue);
});
ami.on('queuememberpause', function (data) {
    emitData2('eventQueueMember', data, 'queues', data.queue);
});

ami.on('queuememberremoved', function (data) {
    emitData2('eventQueueMemberRemoved', data, 'queues', data.queue);
});

ami.on('queuememberadded', function (data) {
    emitData2('eventQueueMemberAdded', data, 'queues', data.queue);
});
ami.on('queuemember', function (data) {
    emitData2('queueStatus', data, 'queues', data.queue);
})
ami.on('cdr', function (data) {
    if (arrDid.hasOwnProperty(data.uniqueid)) delete arrDid[data.uniqueid];
    if (data.destinationcontext == 'from-internal' && data.destination.length > 5 && data.lastapplication == 'Dial') {
        // console.log('________________________________');
        var output = encodeDataToClient(data);
        io.sockets.emit('CdrOut', output);
    }
    else if (data.destinationcontext == 'ext-queues' && data.disposition == 'ANSWERED' && data.destination.length == 5 && data.lastapplication == 'Queue') {
        var output = {
            queue: data.destination,
            event: 'cdr',
            disposition: data.disposition,
        }
        output = encodeDataToClient(output);
        io.sockets.emit('CdrIn', output);
    }
})
ami.on('queuesummary', function (data) {
    // console.log(data);
    var value = {
        'Queue': data.queue,
        'LoggedIn': data.loggedin,
        'Available': data.available,
        'Callers': data.callers,
        'HoldTime': data.holdtime,
        'Channel': data.channel,
        'TalkTime': data.talktime,
        'LongestHoldTime': data.longestholdtime
    };
    emitData2('queueSummary', value, 'queues', data.queue);
});
ami.on('queuemember', function (data) {
    let webhookselect = false;
    Object.keys(arrWebhook).forEach(e => {
        if (arrWebhook[e]['queues'].indexOf(data.queue) > -1) {
            // console.log(data);
            if (arrWebhook[e]['webhook_info'] && arrWebhook[e]['webhook_info']['call'] && arrWebhook[e]['webhook_info']['call'].indexOf('QueueSummary') > -1 && arrWebhook[e]['webhook_url'] && arrWebhook[e]['webhook_url']['callcenter']) {
                webhookselect = arrWebhook[e];
            }
            return;
        }
    })
    let params = {
        event: "monitor2",
        value: data,
        Object: "call"
    }
    if (webhookselect != false) {
        let url = webhookselect['webhook_url']['callcenter'];
        params.value.connector_server = process.env.AMI_ALIAS;
        let requestpost = require('@cypress/request')
        let options = {
            method: 'post',
            body: params,
            json: true,
            url: url,
            rejectUnauthorized: false,
            headers: {

            }
        }
        requestpost(options, function (err, res, body) {
            if (err) {
                // console.log(getTimeFormat(new Date()) + ' | Error Post monitor2 ------')
                // console.log(err);
            } else {
            }
        })
    }
})
ami.on('queuememberremoved', function (data) {
    console.log(data);
    let webhookselect = false;
    Object.keys(arrWebhook).forEach(e => {
        if (arrWebhook[e]['queues'].indexOf(data.queue) > -1) {
            if (arrWebhook[e]['webhook_info'] && arrWebhook[e]['webhook_info']['call'] && arrWebhook[e]['webhook_info']['call'].indexOf('QueueSummary') > -1 && arrWebhook[e]['webhook_url'] && arrWebhook[e]['webhook_url']['callcenter']) {
                webhookselect = arrWebhook[e];
            }
            return;
        }
    })
    let params = {
        event: "monitor2",
        value: data,
        Object: "call"
    }
    params.value.connector_server = process.env.AMI_ALIAS;
    if (webhookselect != false) {
        let url = webhookselect['webhook_url']['callcenter'];
        let requestpost = require('@cypress/request')
        let options = {
            method: 'post',
            body: params,
            json: true,
            url: url,
            rejectUnauthorized: false,
            headers: {

            }
        }
        requestpost(options, function (err, res, body) {
            if (err) {
                console.log(err)
                throw err;
            }
        })
    }
})
ami.on('queuememberadded', function (data) {
    console.log(data);
    let webhookselect = false;
    Object.keys(arrWebhook).forEach(e => {
        if (arrWebhook[e]['queues'].indexOf(data.queue) > -1) {
            if (arrWebhook[e]['webhook_info'] && arrWebhook[e]['webhook_info']['call'] && arrWebhook[e]['webhook_info']['call'].indexOf('QueueSummary') > -1 && arrWebhook[e]['webhook_url'] && arrWebhook[e]['webhook_url']['callcenter']) {
                webhookselect = arrWebhook[e];
            }
            return;
        }
    })
    let params = {
        event: "monitor2",
        value: data,
        Object: "call"
    }
    params.value.connector_server = process.env.AMI_ALIAS;
    if (webhookselect != false) {
        let url = webhookselect['webhook_url']['callcenter'];
        let requestpost = require('@cypress/request')
        let options = {
            method: 'post',
            body: params,
            json: true,
            url: url,
            rejectUnauthorized: false,
            headers: {

            }
        }
        // console.log(webhookselect['webhook_url']['callcenter'])
        requestpost(options, function (err, res, body) {
            if (err) {
                console.log(err)
                throw err;
                return;
            }
            // console.log(body);
        })
    }
})
function emitData2(event, data, type, check) {
    for (let key in listUserConnected) {
        if (typeof check != 'undefined') {
            if (typeof listUserConnected[key][type] != 'undefined') {
                if (listUserConnected[key][type].indexOf(check) > -1) {
                    var targetSocket = io.sockets.sockets.get(key);
                    if (typeof targetSocket != 'undefined' && typeof event != 'undefined') {
                        targetSocket.emit(event, encodeDataToClient(data))
                    }
                }
            }

        }
    }
}
var arrTransfer = [];
var arrVoiceMail = [];
var listUserConnected = new Array();
//Socket.io logic here
io.sockets.on('connection', function (socket) {
    socket.setMaxListeners(0);
    // 'connect' is a reserved event since socket.io 3 (emitting it throws); the client receives it on its own
    socket.on('userConnect', function (clientConnect) {
        if (typeof clientConnect.accountId == 'undefined')
            return;
        var roomName = socket.id;
        clientConnect['socketId'] = socket.id;
        if (clientConnect["extension"] != "" && clientConnect["extension"] != null) {
            console.log(getTimeFormat(new Date()) + ' | Extension ' + clientConnect['extension'] + ' connected');
            extstate = {
                "action": "ExtensionState",
                "exten": clientConnect["extension"],
                "Context": "ext-local"
            }
            clientConnect['channel'] = 'Local/' + clientConnect["extension"] + '@from-queue/n';

            setTimeout(function () {
                ami.action(extstate, function (err, res) {
                    if (res.response == "Success") {
                        let outputParams = {
                            'Exten': clientConnect["extension"],
                            'StatusText': res.statustext,
                            'Channel': res.hint.split(",")[0],
                            'Status': res.status
                        };
                        let output = encodeDataToClient(outputParams);
                        io.sockets.emit('deviceStatus', output);
                    }

                })
            }, 1000)
        }
        if (clientConnect["queues"] != "" && clientConnect["queues"] != null) {
            callActionInitUserConnectv2();
        }
        if (!(roomName in listUserConnected)) {
            listUserConnected[roomName] = clientConnect;
            if (typeof clientConnect['accountId'] != 'undefined') {
            }
        }
    });
    socket.on('actionPeerStatus', function (data) {
        ami.action({ 'action': 'PJSIPShowEndpoints' }, function (err, req) { 
            console.log(JSON.stringify(req));
        });
        ami.action({ 'action': 'PJSIPShowContacts' }, function (err, req) { console.log(JSON.stringify(req)); });
    });
    socket.on('reinitcall', function (req) {
        console.log('reinitcall')
        callActionInitUserConnect();
    });
    socket.on('getStatusExtension', function (req) {
        let extstate = {
            "action": "ExtensionState",
            "exten": req["extension"],
            "Context": "ext-local"
        }
        ami.action(extstate, function (err, res) {
            if (res.response == "Success") {
                let outputParams = {
                    'Exten': req["extension"],
                    'StatusText': res.statustext,
                    'Channel': res.hint.split(",")[0],
                    'Status': res.status
                };
                let output = encodeDataToClient(outputParams);
                io.sockets.emit('deviceStatus', output);
            }
        })
    })
    socket.on('reinitCoreShowChannel', function (req) {
        ami.action({ 'action': 'CoreShowChannels' }, function (evt, data) {

        });
    })
    socket.on('initCallAction', function (data) {
        // if (data.queue != "" && typeof data.queue != "undefined") {
        //     console.log(getTimeFormat(new Date()) + ' | initCallAction');
        // }
        // else {
        //     console.log(getTimeFormat(new Date()) + ' | initCallAction queue ' + data.queue);
        // }
        callActionInitUserConnect();
    })
    socket.on('initCallActionStatus', function (data) {
        callActionUserStatus();
    })
    socket.on('disconnect', function (clientConnect) {
        // printlog('Extension '+(typeof listUserConnected[socket.id]['extension']!='undefined')?listUserConnected[socket.id]['extension']:null+ ' disconnected');
        leaveRoomBySocketID(socket);
    });
    ami.on('managerevent', function (data) {
        if (data.event == 'DTMFEnd' && data.context == 'ext-queues' && data.digit == '#') {
            arrVoiceMail[data.uniqueid] = data.exten;
        }
        if (data.event == 'Cdr' && data.destinationcontext == 'voicebox') {
            console.log(data);
            if (arrVoiceMail.hasOwnProperty(data.uniqueid)) {
                console.log(data);
                data.destination = arrVoiceMail[data.uniqueid];
                io.sockets.emit('VoiceMail', encodeDataToClient(data));
                delete arrVoiceMail[data.uniqueid];
            }
        }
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
        // if(data.event!='PeerStatus'){
        //     console.log(data.event)
        // }
        //lấy file ghi âm 
        if (data.event == 'Newexten' && (data.application == 'AGI' || data.application == 'MixMonitor') && (data.appdata).match('.WAV')) {
            // console.log(data);
            let curContext = data.context, curAppData = data.appdata,
                extChannel = data.channel, checkExt = '';
            recordingFile = '';
            if (extChannel != '') {
                if (extChannel.match('SIP/') != null) {
                    checkExt = extChannel.substring(extChannel.lastIndexOf("SIP/") + 4, extChannel.lastIndexOf("-"));
                } else if (extChannel.match('Local/') != null) {
                    checkExt = extChannel.substring(extChannel.lastIndexOf("Local/") + 6, extChannel.lastIndexOf("@"));
                }
            }
            switch (curContext) {
                case 'agentqueue':          //inbound
                    recordingFile = (curAppData).split(',')[0];
                    break;

                case 'macro-hangupcall':    //outbound
                    recordingFile = (curAppData).split(',')[2];
                    break;
            }
            recordingFile = recordingFile.replace('data/callrecording/', '');
            recordingFile = recordingFile.replace('var/spool/asterisk/monitor/', '');
            if (recordingFile != '') {
                emitData(checkExt, data, 'record');
            }
        }


    });
    ami.on('dialstate', function (data) {
        if (data.destexten && data.destexten.length == 5) {
            data.channel = data.destchannel;
            extension = getExtension(data.destchannel);
            data.destexten = data.connectedlinenum;
            data.connectedlinenum = '<unknown>';
        }
        // console.log(data);
        var output = encodeDataToClient(data);
        io.sockets.emit('eventCallCusToQueue', output);
    });

    socket.on('click2call', function (req) {
        if (listUserConnected instanceof Array && typeof listUserConnected[socket.id] != 'undefined') {
            var data = listUserConnected[socket.id];
            var called = req.called;
            var variables = req.variables || {};

            var userId = data.accountId || '';
            var caller = data.extension || '';
            var channel = data.channelOut || '';
            var context = data.context || '';

            if (caller == '' || called == '') {
                socket.emit('messageBox' + userId, encodeDataToClient({ type: 'error', message: 'Empty caller or called.' }));
                return;
            }
            var callInfo = {
                'action': 'originate',
                'channel': channel,
                'context': context,
                'callerid': caller,
                'exten': called,
                'priority': 1,
                'async': true,
                'variable': variables
            };
            // console.log(callInfo);
            ami.action(callInfo, function (err, res) {
                if (res.response == 'Error') {
                    socket.emit('messageBox' + userId, encodeDataToClient({ type: 'error', message: res.message }));
                    return;
                } else {
                    let mess = {
                        type: 'recall',
                        queuelog_misscall_id: req.id,
                        userId: req.userId || '',
                        userName: req.userName || '',
                        groupId: data.groupId || '',
                    }
                    io.sockets.emit('updateRecall' + data.groupId, encodeDataToClient(mess));
                    // io.sockets.connected[socket.id].emit('updateMissCall', { queuelog_misscall_id:req.id });
                }
            });
        }
    });

    socket.on('hangupCall', function (req) {
        if (listUserConnected instanceof Array && typeof listUserConnected[socket.id] != 'undefined') {
            var data = listUserConnected[socket.id];

            var userId = data.accountId || '';
            var channel = req.channel || '';
            if (channel == '') {
                socket.emit('messageBox' + userId, encodeDataToClient({ type: 'error', message: 'Empty info, can not hangup.' }));
                return;
            }
            var hangupInfo = {
                'action': 'hangup',
                'channel': channel
            };
            ami.action(hangupInfo, function (err, res) {
                if (res.response == 'Error') {
                    socket.emit('messageBox' + userId, encodeDataToClient({ type: 'error', message: res.message }));
                    return;
                }
            });
        }
    });
    socket.on('transferCall', function (data) {
        let redirectCall = {
            "Action": "Redirect",
            "Channel": data.channel,
            "Exten": data.extension,
            "Context": "from-internal-xfer",
            "Priority": 1,
        }
        ami.action(redirectCall, function (err, rq) {
            // console.log(rq);
            // res.send({ code: 500, message: rq })
            if (rq.response == 'Error') {
                socket.emit('messageBox' + data.userId, encodeDataToClient({ type: 'error', message: 'Cannot Transfer' }));
            }
            else {
                socket.emit('messageBox' + data.userId, encodeDataToClient({ type: 'success', message: 'Transfer Success' }));
            }
        })
    })
    socket.on('getExtensionInQueue', function (data) {
        let Command = {
            'action': 'Command',
            'Command': 'queue show ' + data.queue,
        };
        ami.action({ 'action': 'QueueStatus', 'Queue': data.queue }, function (err, rq) {
        })
        ami.action(Command, function (err, rq) {
        });
    })
    socket.on('addMemberToQueue', function (data) {
        if ((!data.queue && !data.extension) || (data.queue == "" || data.extension == "")) {
            return;
        }
        let penalty = 0;
        if (typeof data.penalty != 'undefined' && (data.penalty || data.penalty != "")) {
            penalty = data.penalty;
        }
        let addQueueMember = {
            "action": "QueueAdd",
            "Queue": data.queue,
            "Interface": "Local/" + data.extension + "@from-queue/n",
            "Penalty": penalty
        }
        ami.action(addQueueMember, function (err, rq) {
            io.sockets.emit('addMemberToQueue', encodeDataToClient(data))
        })
    })
    socket.on('removeMemberInQueue', function (data) {
        if ((!data.queue && !data.extension) || (data.queue == "" || data.extension == "")) {
            return;
        }
        let removeQueueMember = {
            "action": "QueueRemove",
            "Queue": data.queue,
            "Interface": "Local/" + data.extension + "@from-queue/n"
        }
        ami.action(removeQueueMember, function (err, rq) {
            io.sockets.emit('removeMemberInQueue', encodeDataToClient(data))
        })
    })
    socket.on('loginQueue', function (data) {
        let penalty = 0;
        if (data.penalty || data.penalty != "") {
            penalty = data.penalty;
        }
        let addQueueMember = {
            "action": "queueadd",
            "queue": data.queue,
            "interface": "Local/" + data.agentId + "@agentqueue/n",
            "membername": data.agentId,
            "stateinterface": 'hint:' + data.extension + "@ext-local",
            "penalty": penalty
        }
        ami.action(addQueueMember, function (err, rq) {
            if (err) {
                // console.log(getTimeFormat(new Date()) + ' | Error Step 1 LoginQueue ' + data.queue);
                // console.log(err);
                // console.log('--------------------------------------');
                socket.emit('messageBox' + data.agentId, encodeDataToClient({ type: 'error', message: err.message }));
            }
            else {
                // console.log(getTimeFormat(new Date()) + ' | Success Step 1 LoginQueue ' + data.queue);
                let actionQueueLog = {
                    "action": "queuelog",
                    "interface": "Local/" + data.agentId + "@agentqueue/n",
                    "queue": data.queue,
                    "event": 'AGENTLOGIN',
                    "message": data.extension
                }
                ami.action(actionQueueLog, function (err2, rq2) {
                    // console.log('queuelog', rq2);
                    if (err2) {
                        // console.log(getTimeFormat(new Date()) + ' | Error Step 2 LoginQueue ' + data.queue);
                        // console.log(err2);
                        // console.log('--------------------------------------');
                        socket.emit('messageBox' + data.agentId, encodeDataToClient({ type: 'error', message: err2.message }));
                    }
                    else {
                        // console.log(getTimeFormat(new Date()) + ' | Success Step 2 LoginQueue ' + data.queue);
                        let command = {
                            "action": 'command',
                            "command": 'DATABASE PUT agentqueue ' + data.agentId + ' SIP/' + data.extension
                        }
                        // console.log(command);
                        ami.action(command, function (err3, rq3) {
                            // console.log('command', rq3);
                            if (err3) {
                                // console.log(getTimeFormat(new Date()) + ' | Error Step 3 LoginQueue ' + data.queue);
                                // console.log(err3);
                                // console.log('--------------------------------------');
                                socket.emit('messageBox' + data.agentId, encodeDataToClient({ type: 'error', message: err3.message }));
                            }
                            else {
                                // if (rq3.response == "Success") {
                                // console.log(getTimeFormat(new Date()) + ' | Success Step 3 LoginQueue ' + data.queue);
                                console.log('*** ' + getTimeFormat(new Date()) + ' | Action: Login ' + data.agentId + ' - Queue ' + data.queue);
                                socket.emit('messageBox' + data.agentId, encodeDataToClient({ type: 'success', message: rq3.message }));
                            }
                        })
                    }
                })
            }
        })
    })
    socket.on('logoutQueue', function (data) {
        let removeQueueMember = {
            "action": "QueueRemove",
            "queue": data.queue,
            "interface": "Local/" + data.agentId + "@agentqueue/n"
        }
        ami.action(removeQueueMember, async function (err, rq) {
            if (err) {
                // console.log(getTimeFormat(new Date()) + ' | Error Step 1 LogoutQueue ' + data.queue);
                // console.log(err);
                // console.log('--------------------------------------');
                socket.emit('messageBox' + data.agentId, encodeDataToClient({ type: 'error', message: err.message }));
            } else {
                // console.log(getTimeFormat(new Date()) + ' | Success Step 1 LogoutQueue ' + data.queue);
                let command = {
                    "action": "command",
                    "command": 'queue show'
                }
                console.log('*** ' + getTimeFormat(new Date()) + ' | Action: Logout ' + data.agentId + ' - Queue ' + data.queue);
                socket.emit('messageBox' + data.agentId, encodeDataToClient({ type: 'success', message: rq.message }));

            }
        })
    })
    socket.on('pauseQueue', function (data) {
        if (!data.paused) {
            data.paused = false;
        }
        let pauseAgent = {
            "action": "queuepause",
            "paused": data.paused,
            "queue": data.queue,
            "interface": "Local/" + data.agentId + "@agentqueue/n",
            "membername": data.agentId,
            "stateinterface": 'hint:' + data.extension + "@ext-local"
        }
        if (data.reason) {
            pauseAgent['reason'] = data.reason;
        }
        else {
            pauseAgent['reason'] = "ACW";
        }
        // console.log(pauseAgent);
        ami.action(pauseAgent, function (err, rq) {
            // console.log(JSON.stringify(rq));
            if (err) {
                // console.log(getTimeFormat(new Date()) + ' | Error Step 1 PauseQueue ' + data.queue);
                // console.log(err);
                // console.log('--------------------------------------');
                socket.emit('messageBox' + data.agentId, encodeDataToClient({ type: 'error', message: err.message }));
            }
            else {
                console.log('*** ' + getTimeFormat(new Date()) + ' | Action: Pause ' + data.agentId + ' - Queue ' + data.queue + ' - Reason: ' + data.reason);
                socket.emit('messageBox' + data.agentId, encodeDataToClient({ type: 'success', message: rq.message }));
            }
        })
    })
    /// nghe xen
    socket.on('chanspy', function (data) {
        if (!data.extension || data.extension == null || data.extension.trim() == "") {
            return;

        }
        var callInfo = {
            'action': 'originate',
            'application': 'chanspy',
            'context': "default",
            'callerid': data.extension,
            'exten': data.extension,
            'channel': "SIP/" + data.extension,
            'data': "SIP/" + data.spyExten + ",qw",
            'priority': 1,
            'async': true,
            'timeout': 30000, //ms
        };
        if (listUserConnected instanceof Array && typeof listUserConnected[socket.id] != 'undefined') {
            var data = listUserConnected[socket.id];
            var userId = data.accountId || '';
            ami.action(callInfo, function (err, res) {
                if (res.response == 'Error') {
                    socket.emit('messageBox' + userId, encodeDataToClient({ type: 'error', message: res.message }));
                    return;
                }
            });
        }

    })
    // nghe lén
    socket.on('eavesDropCall', function (data) {
        if (!data.extension || data.extension == null || data.extension.trim() == "") {
            return;
        }
        var callInfo = {
            'action': 'originate',
            'application': 'chanspy',
            'context': "default",
            'callerid': data.extension,
            'exten': data.extension,
            'channel': "SIP/" + data.extension,
            'data': "SIP/" + data.spyExten + ",q",
            'priority': 1,
            'async': true,
            'timeout': 30000, //ms
        };
        ami.action(callInfo, function (err, res) {
            if (res.response == 'Error') {
                socket.emit('messageBox' + userId, encodeDataToClient({ type: 'error', message: res.message }));
                return;
            }
        });
    })
    socket.on('pauseAgent', function (data) {
        if (!data.channel || data.channel == null || data.channel.trim() == "" || !data.queue || data.queue == null || data.queue.trim() == "") {
            return;
        }
        if (!data.paused) {
            data.paused = false;
        }
        let pauseAgent = {
            "Action": "QueuePause",
            "Interface": data.channel,
            "Paused": data.paused,
            "Queue": data.queue
        }
        ami.action(pauseAgent, function (err, rq) {
        })
    })
    socket.on('monitorAction', function (data) {
        // console.log(data);
        if (listUserConnected instanceof Array && typeof listUserConnected[socket.id] != 'undefined') {
            var info = listUserConnected[socket.id];
            var userId = info.accountId || '';
            switch (data.type) {
                case 'logoutQueue':
                    break;
                case 'loginQueue':
                    break;
                case 'hangupCall':
                    actionAMI(data.callInfo, data, userId, socket);
                    break;
                case 'chanspyCall':
                    var callInfo2 = {
                        'action': 'originate',
                        'application': 'chanspy',
                        'context': data.callInfo.context,
                        'callerid': 'INVITE_SWP <0000' + data.callInfo.spyExtension + '>',
                        'exten': data.callInfo.curExtension,
                        'channel': "Local/" + data.callInfo.curExtension + '@' + data.callInfo.context + '/n',
                        'data': "SIP/" + data.callInfo.spyExtension + ",qwE",
                        'priority': 1,
                        'account': data.callInfo.account,
                        'async': true,
                        'timeout': 30000, //ms
                    };
                    actionAMI(callInfo2, data, userId, socket);
                    break;
                case 'eavesDropCall':
                    var callInfo2 = {
                        'action': 'originate',
                        'application': 'chanspy',
                        'context': data.callInfo.context,
                        'callerid': 'INVITE_SPY <0000' + data.callInfo.spyExtension + '>',
                        'exten': data.callInfo.curExtension,
                        'channel': "Local/" + data.callInfo.curExtension + '@' + data.callInfo.context + '/n',
                        'data': "SIP/" + data.callInfo.spyExtension + ",qE",
                        'priority': 1,
                        'account': data.callInfo.account,
                        'async': true,
                        'timeout': 30000, //ms
                    };
                    actionAMI(callInfo2, data, userId, socket);
                    break;
                case 'meetMeCall':
                    if (data.context == "") data.context = 'default';
                    let channel = "SIP/" + data.callInfo.curExtension;
                    let spyExten = "SIP/" + data.callInfo.spyExtension + ",qB";
                    // console.log(spyExten);  
                    var meetme = {
                        'action': 'originate',
                        'application': 'chanspy',
                        'context': data.callInfo.context, //default
                        'callerid': data.callInfo.curExtension,
                        'exten': data.callInfo.curExtension,
                        'channel': channel,
                        'data': spyExten,
                        'priority': 1,
                        'async': true,
                        'timeout': 30000, //ms
                    };
                    console.log('____________________ACTION MEETME ______________________________');
                    console.log(meetme);
                    ami.action(meetme, function (err, res) {
                        if (res.response == 'Error') {
                            return;
                        } else {
                            console.log(res);
                        }
                    })
                    break;
                default:
                    break;
            }
        }
    })
    //v2
    socket.on('loginQueuev2', function (data) {
        if (listUserConnected.hasOwnProperty(socket.id) && typeof listUserConnected[socket.id]['channel'] != 'undefined') {
            debug(listUserConnected[socket.id]['channel'], 'login queue', data);
            let userInfo = listUserConnected[socket.id];
            var queueAddInfo = {
                'action': 'queueadd',
                'interface': userInfo.channel,
                'queue': data.queue,
                'membername': userInfo.agentName,
                'stateinterface': 'hint:' + userInfo.extension + '@ext-local'
            }, queueLogInfo = {
                'action': 'queuelog',
                'interface': userInfo.channel,
                'queue': data.queue,
                'event': 'AGENTLOGIN',
                'message': userInfo.extension
            }
            ami.action(queueAddInfo, function (errA, resA) {
                if (resA.response == 'Success') {
                    ami.action(queueLogInfo, function (errB, resB) {
                        if (resB.response == 'Success') {
                            debug('Success LoginQueue', resB);
                        }
                    })
                } else {
                    // if(resA.message == 'Unable to add interface: Already there'){

                    // }
                }
            })
            debug('queueAddInfo', queueAddInfo);
            debug('queueLogInfo', queueLogInfo);
        } else {
            debug(socket.id, 'login queue failed!!!');
        }

    });

    //v3
    socket.on('loginQueuev3', function (data) {
        let channel = 'Local/' + data.extension + '@from-queue/n';
        let penalty = typeof data.penalty != 'undefined' ? data.penalty : '0';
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
    socket.on('logoutQueuev2', function (data) {
        if (typeof data.extension != 'undefined' && data.extension != '') {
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

        } else {
            if (listUserConnected.hasOwnProperty(socket.id) && typeof listUserConnected[socket.id]['channel'] != 'undefined') {
                debug(listUserConnected[socket.id]['channel'], 'logout queue', data);
                let userInfo = listUserConnected[socket.id];
                var queueRemoveInfo = {
                    'action': 'queueremove',
                    'interface': userInfo.channel,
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
            } else {
                debug(socket.id, 'logout queue failed!!!');
            }
        }

    });
    socket.on('pauseQueuev2', function (data) {
        if (typeof data.extension != 'undefined' && data.extension != '') {
            // console.log(data);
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
        } else {
            if (listUserConnected.hasOwnProperty(socket.id) && typeof listUserConnected[socket.id]['channel'] != 'undefined') {
                debug(listUserConnected[socket.id], 'pause queue', data);
                let userInfo = listUserConnected[socket.id];
                var command = 'queue ' + data.actionType + ' member ' + userInfo.channel + ' queue ' + data.queue + ' reason \"' + data.reason + '\"';
                console.log(command);
                ami.action({ 'action': 'command', 'command': command }, function (err, res) {
                    if (err) {
                        debug('Error Pause/UnPause', err);
                    }
                    if (res.response == 'Success') {
                        debug('Success Pause/UnPause ', res);
                    }
                });
            }
            else {
                debug(socket.id, 'pause queue failed!!!');
            }
        }

    });
    socket.on('reloadQueuev2', function (data) {
        callActionInitUserConnectv2();
    })
    socket.on('updateMisscall', function (data) {
        let mess = {};
        if (data.type == 'note') {
            mess = {
                type: 'note',
                queuelog_misscall_id: data.queuelog_misscall_id,
                recall_note: data.recall_note,
                userId: data.userId || '',
                userName: data.userName || '',
                groupId: data.groupId || '',
            }
        }
        if (data.type == 'note_status') {
            mess = {
                type: 'note_status',
                queuelog_misscall_id: data.queuelog_misscall_id,
                recall_note_status: data.recall_note_status,
                userId: data.userId || '',
                userName: data.userName || '',
                groupId: data.groupId || '',
            }
        }

        io.sockets.emit('updateRecall' + data.groupId, encodeDataToClient(mess));
    })
    socket.on('loginQueueWithAgentId', function (data) {
        if (listUserConnected.hasOwnProperty(socket.id) && typeof listUserConnected[socket.id]['channel'] != 'undefined') {
            debug(listUserConnected[socket.id]['channel'], 'login queue', data);
            let userInfo = listUserConnected[socket.id];
            let channel = "Local/" + userInfo.agentId + "@agentqueue/n";
            var queueAddInfo = {
                'action': 'queueadd',
                'interface': channel,
                'queue': data.queue,
                'membername': userInfo.agentId,
                'stateinterface': 'hint:' + userInfo.extension + '@ext-local'
            }, queueLogInfo = {
                'action': 'queuelog',
                'interface': channel,
                'queue': data.queue,
                'event': 'AGENTLOGIN',
                'message': userInfo.extension
            }, command = {
                "action": 'command',
                "command": 'DATABASE PUT agentqueue ' + userInfo.agentId + ' SIP/' + userInfo.extension
            }
            ami.action(queueAddInfo, function (errA, resA) {
                if (resA.response == 'Success') {
                    ami.action(queueLogInfo, function (errB, resB) {
                        if (resB.response == 'Success') {
                            ami.action(command, function (errC, resC) {
                                debug('Success LoginQueue', resC);
                            })
                        }
                    })
                }
            })
            debug('queueAddInfo', queueAddInfo);
            debug('queueLogInfo', queueLogInfo);
        } else {
            debug(socket.id, 'login queue failed!!!');
        }
    });
    socket.on('logoutQueueWithAgentId', function (data) {
        if (listUserConnected.hasOwnProperty(socket.id) && typeof listUserConnected[socket.id]['channel'] != 'undefined') {
            debug(listUserConnected[socket.id]['channel'], 'login queue', data);
            let userInfo = listUserConnected[socket.id];
            let channel = "Local/" + userInfo.agentId + "@agentqueue/n";
            var queueRemoveInfo = {
                'action': 'queueremove',
                'interface': channel,
                'queue': data.queue
            };
            ami.action(queueRemoveInfo, function (errA, resA) {
                if (resA.response == 'Success') {
                    let command = {
                        "action": "command",
                        "command": 'queue show'
                    }
                    ami.action(command, async function (errB, resB) {
                        let arr = resB.output, hint = 'hint:' + userInfo.extension + '@ext-local', flag = false;
                        let check = await find(arr, hint);
                        if (parseInt(check.length + 1) <= 1) {
                            flag = true;
                            console.log(getTimeFormat(new Date()) + ' | Agent is logging in 1 queue ----> DEL');
                        }
                        if (flag) {
                            let command2 = {
                                "action": "command",
                                "command": 'DATABASE DEL agentqueue ' + userInfo.agentId
                            }
                            ami.action(command2, async function (errC, resC) {
                                if (errC) {
                                    console.log(getTimeFormat(new Date()) + ' | Error Step 2 LogoutQueue ' + data.queue);
                                    console.log(errC);
                                    console.log('--------------------------------------');
                                } else {
                                    if (resC.response == 'Success') {
                                        console.log('*** ' + getTimeFormat(new Date()) + ' | Action: Logout ' + userInfo.extension + ' - Queue ' + data.queue);
                                        // console.log({ "code": 200, "data": data, "result": rq3 });
                                    } else {
                                        console.log(getTimeFormat(new Date()) + ' | Failed Step 2 LogoutQueue ' + data.queue);
                                        console.log(resC);
                                        console.log('--------------------------------------');
                                    }
                                }
                            })
                        }
                        else {
                            console.log('*** ' + getTimeFormat(new Date()) + ' | Action: Logout ' + userInfo.extension + ' - Queue ' + data.queue);
                        }
                    })
                }
            })
            debug('queueRemoveInfo', queueRemoveInfo);
        } else {
            debug(socket.id, 'logout queue failed!!!');
        }
    });
    socket.on('pauseQueueWithAgentId', function (data) {
        if (listUserConnected.hasOwnProperty(socket.id) && typeof listUserConnected[socket.id]['channel'] != 'undefined') {
            debug(listUserConnected[socket.id]['channel'], 'login queue', data);
            let userInfo = listUserConnected[socket.id];
            let channel = "Local/" + userInfo.agentId + "@agentqueue/n";
            var command = 'queue ' + data.actionType + ' member ' + channel + ' queue ' + data.queue + ' reason \"' + data.reason + '\"';
            ami.action({ 'action': 'command', 'command': command }, function (err, res) {
                if (err) {
                    debug('Error Pause/UnPause', err);
                }
                if (res.response == 'Success') {
                    debug('Success Pause/UnPause ', res);
                }
            });
            debug('pauseQueueWithAgentId', command);
        } else {
            debug(socket.id, 'login queue failed!!!');
        }
    });
});
function actionAMI(callInfo, data, userId, socket) {
    // console.log('actionAMI');
    console.log(callInfo);
    ami.action(callInfo, function (err, res) {
        console.log(getTimeFormat(new Date()) + ' | --- Action ' + data.type + ' ---------------');
        if (res.response == 'Error') {
            console.log(getTimeFormat(new Date()) + ' | --- Error Action ' + data.type + ' ---------------');
            // socket.emit('messageBox' + userId, encodeDataToClient({ type: 'error', message: res.message }));
            return;
        } else {
            console.log(res);
            console.log(getTimeFormat(new Date()) + ' | --- Success Action ' + data.type + ' ---------------');
            // socket.emit('messageBox' + userId, encodeDataToClient({ type: 'success', message: res.message }));
        }
    });
}
ami.on('queuesummary', function (data) {
    var value = {
        'Queue': data.queue,
        'LoggedIn': data.loggedin,
        'Available': data.available,
        'Callers': data.callers,
        'HoldTime': data.holdtime,
        'Channel': data.channel,
        'TalkTime': data.talktime,
        'LongestHoldTime': data.longestholdtime
    };
    let webhookselect = false;
    Object.keys(arrWebhook).forEach(e => {
        if (arrWebhook[e]['queues'].indexOf(data.queue) > -1) {
            if (arrWebhook[e]['webhook_info'] && arrWebhook[e]['webhook_info']['call'] && arrWebhook[e]['webhook_info']['call'].indexOf('QueueSummary') > -1 && arrWebhook[e]['webhook_url'] && arrWebhook[e]['webhook_url']['callcenter']) {
                webhookselect = arrWebhook[e];
            }
            return;
        }
    })
    let params = {
        event: "monitor",
        value: value,
        Object: "call"
    }
    if (webhookselect != false) {
        let url = webhookselect['webhook_url']['callcenter'];
        // if(url == 'https://freshdesk-cti.mipbx.vn/call') url = 'http://localhost:7101/call';
        let requestpost = require('@cypress/request')
        let options = {
            method: 'post',
            body: params,
            json: true,
            url: url,
            rejectUnauthorized: false,
            headers: {

            }
        }
        requestpost(options, function (err, res, body) {
            if (err) {
                throw err;
                return;
            }
        })
    }
    io.sockets.emit('queueSummary', encodeDataToClient(value));
});
ami.on('queuestatus', function (data) {
    let webhookselect = false;
    Object.keys(arrWebhook).forEach(e => {
        if (arrWebhook[e]['queues'].indexOf(data.queue) > -1) {
            if (arrWebhook[e]['webhook_info'] && arrWebhook[e]['webhook_info']['call'] && arrWebhook[e]['webhook_info']['call'].indexOf('QueueSummary') > -1 && arrWebhook[e]['webhook_url'] && arrWebhook[e]['webhook_url']['callcenter']) {
                webhookselect = arrWebhook[e];
            }
            return;
        }
    })
    let params = {
        event: "monitor",
        value: data,
        Object: "call"
    }
    if (webhookselect != false) {
        let url = webhookselect['webhook_url']['callcenter'];
        // if(url == 'https://freshdesk-cti.mipbx.vn/call') url = 'http://localhost:7101/call';
        let requestpost = require('@cypress/request')
        let options = {
            method: 'post',
            body: params,
            json: true,
            url: url,
            rejectUnauthorized: false,
            headers: {

            }
        }
        requestpost(options, function (err, res, body) {
            if (err) {
                console.log(err)
                throw err;
                return;
            }
        })
    }
})
var intervalInit = false;
function callActionUserStatus() {
    ami.action({ 'action': 'ExtensionStateList' }, function (err, req) { });
    ami.action({ 'action': 'CoreShowChannels' }, function (err, req) { });
}
function callActionInitUserConnect() {
    if (intervalInit === false) {
        ami.action({ 'action': 'QueueSummary' }, function (evt, data) {
            // console.log(data);

        }); //=> call event queuesummary
        //Detai extension in queue ========> Event: QueueMember, QueueEntry
        ami.action({ 'action': 'QueueStatus' }, function (evt, data) {
            // console.log(data);

        });
        ami.action({ 'action': 'ExtensionStateList' }, function (evt, data) {
            // console.log(data);

        }); //=> call event extensionstatus
        ami.action({ 'action': 'CoreShowChannels' }, function (evt, data) {
            // console.log(data);

        });
        //=> call event queuesummary
        intervalInit = true;
        setTimeout(function () {
            intervalInit = false;
        }, 5000)
    }
}
function callActionInitUserConnectv2() {
    ami.action({ 'action': 'QueueSummary' }, function (evt, data) { });
    ami.action({ 'action': 'QueueStatus' }, function (evt, data) { });
}
function callApi(url = "", message = "") {

    requestify.get(url).then(function (res) {
        //console.log(res.getBody().message + message);
    })
}
function encodeDataToClient(data) {
    return Buffer.from(JSON.stringify(data)).toString('base64');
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
                console.log('Webhook config loaded:', name, 'extensions', arrWebhook[name].extensions.join(','), 'queues', arrWebhook[name].queues.join(','));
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
function getExtension(channel) {
    let extension = channel.split('-');
    extension = extension[0].split('/');
    extension = extension[extension.length - 1];
    if (isNaN(extension)) {
        let extNum = extension.match(/\d+/g);
        if (extNum != null) {
            if (extNum.constructor === Array) {
                extension = extNum[0];
            }
        }
    }
    return extension;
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
function emitData(extension, data, type) {
    Object.keys(listUserConnected).forEach(index => {
        if (listUserConnected[index]['extension'] == extension) {
            io.sockets.emit(type + listUserConnected[index]['accountId'], data);
        }
    })
}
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
    io.sockets.emit('callEvent', encodeDataToClient(params));
    // sendPostRequestv2(url,params);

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
var arrChanspy = [];
ami.on('meetmejoin', function (data) {
    // console.log(data)
    if (checkExtension(data.channel) == data.exten) {
        let params = {
            object: 'call',
            event: 'meetme',
            value: {
                // type:'INVITE_SPY',
                type: 'INVITE_CONF',
                // type: data.connectedlinename,
                status: 'on',
                chanspychannel: data.channel,
                extension: checkExtension(data.channel),
                // agentId:data.spyeraccountcode,
            }
        }
        // console.log(params);
        io.sockets.emit('callEvent', encodeDataToClient(params));
    } else if (data.calleridnum == data.exten) {
        let params = {
            object: 'call',
            event: 'meetme',
            value: {
                // type:'INVITE_SPY',
                type: 'INVITE_CONF',
                // type: data.connectedlinename,
                status: 'on',
                chanspychannel: data.channel,
                extension: data.calleridnum,
                // agentId:data.spyeraccountcode,
            }
        }
        // console.log(params);
        io.sockets.emit('callEvent', encodeDataToClient(params));
    }
});
ami.on('meetmeleave', function (data) {
    // console.log(data);
    if (checkExtension(data.channel) == data.exten) {
        let params = {
            object: 'call',
            event: 'meetme',
            value: {
                type: 'INVITE_CONF',
                // type: data.connectedlinename,
                status: 'off',
                chanspychannel: data.channel,
                extension: checkExtension(data.channel),
                // agentId:data.spyeraccountcode,
            }
        }
        // console.log(params);
        io.sockets.emit('callEvent', encodeDataToClient(params));
    } else if (data.calleridnum == data.exten) {
        let params = {
            object: 'call',
            event: 'meetme',
            value: {
                // type:'INVITE_SPY',
                type: 'INVITE_CONF',
                // type: data.connectedlinename,
                status: 'off',
                chanspychannel: data.channel,
                extension: data.calleridnum,
                // agentId:data.spyeraccountcode,
            }
        }
        // console.log(params);
        io.sockets.emit('callEvent', encodeDataToClient(params));
    }
})
ami.on('chanspystart', function (data) {
    // console.log(data);
    // if(data.spyerconnectedlinename == 'INVITE_SPY'){
    let params = {
        object: 'call',
        event: 'chanspy',
        value: {
            // type:'INVITE_SPY',
            type: data.spyerconnectedlinename,
            status: 'on',
            chanspychannel: data.spyerchannel,
            extension: checkExtension(data.spyeechannel),
            extensionChanspyTo: data.spyercalleridnum,
            agentId: data.spyeraccountcode,
        }
    }
    // console.log(params);
    io.sockets.emit('callEvent', encodeDataToClient(params));
    arrChanspy[data.spyeruniqueid] = {
        extension: checkExtension(data.spyeechannel),
        extensionChanspyTo: data.spyercalleridnum,
        agentId: data.spyeraccountcode,
        // type: 'INVITE_SPY',
        type: data.spyerconnectedlinename,
        chanspychannel: data.spyerchannel
    }
    // }
});
ami.on('chanspystop', function (data) {
    // console.log(data);
    if (arrChanspy.hasOwnProperty(data.spyeruniqueid)) {
        let value = JSON.parse(JSON.stringify(arrChanspy[data.spyeruniqueid]));
        let params = {
            object: 'call',
            event: 'chanspy',
            value: value
        }
        params.value.status = 'off'
        // console.log(params);
        io.sockets.emit('callEvent', encodeDataToClient(params));
        setTimeout(() => { delete arrChanspy[data.spyeruniqueid] }, 1000);
    }
})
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
        let requestpost = require('@cypress/request');
        let options = {
            method: 'post',
            body: arrAbadon[data.linkedid].params,
            json: true,
            url: arrAbadon[data.linkedid].url,
            rejectUnauthorized: false,
            headers: {
            }
        }
        requestpost(options, function (err, res, body) {
            if (err) {
            } else {
                console.log(getTimeFormat(new Date()), 'SEND EVENT ABANDON SUCCESS');
                console.log(JSON.stringify(body));
                delete arrAbadon[data.linkedid];
            }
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
    // console.log(data);
    if (data.event == "PeerStatus") {
        let output = {
            name: (data.peer).split('/')[1],
            status: data.peerstatus,
            host: (data.peerstatus == 'Registered') ? data.address.split(':')[0] : '-none-',
            ipport: (data.peerstatus == 'Registered') ? data.address.split(':')[1] : '0',
        }
        io.sockets.emit('peerStatus', encodeDataToClient(output));
    }
    if (data.event == "PeerEntry") {
        // console.log(data);
        if (!isNaN(data.objectname)) {
            actionGetDevicePeer(data.objectname, 'ALLVARS', function (res) {
                let device = ((res.output[64]).split(':'))[1];
                data['device'] = device;
                let output = {
                    'name': data.objectname,
                    'host': data.ipaddress,
                    'dynamic': data.dynamic,
                    'forcerport': data.forcerport,
                    'comedia': data.comedia,
                    'acl': data.acl,
                    'ipport': data.ipport,
                    'status': data.status,
                    'device': data.device
                }
                io.sockets.emit('peerEntry', encodeDataToClient(output));
            });
        }
    }
    if (data.event === 'EndpointList') {
        if (data.auths != '') {
            let output = {
                name: data.objectname,
                status: data.devicestate,
            }
            io.sockets.emit('peerStatus', encodeDataToClient(output));
        }
    }
    if (data.event === 'EndpointDetail') {
        // console.log('Endpoint detail:', data);
    }
    if (data.event === 'ContactList') {
        // console.log('Contact info:', data);
        let output = {
            name: data.endpoint,
            device: data.useragent,
            host: data.viaaddr,
            ipport: data.viaport,
        }
        io.sockets.emit('peerStatus', encodeDataToClient(output));
    }
    if (data.event == "ContactStatus") {
        const usec = parseInt(data.roundtripusec, 10); // microseconds
        const pingMs = Math.round(usec / 1000);        // làm tròn thành số nguyên (ms)
        let output = {
            name: data.endpointname,
            ping: pingMs,
        }
        io.sockets.emit('peerStatus', encodeDataToClient(output));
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

    let flag = true;
    params.value.connector_server = process.env.AMI_ALIAS || 'voice_server_1';
    if (flag) {
        let requestpost = require('@cypress/request');
        let options = {
            method: 'POST',
            body: params,
            json: true,
            url: url,
            rejectUnauthorized: false
        }
        // console.log(options);
        if (params.event != 'AgentStatus') {
            // params.value.connector_server = 'voice_server_8';
            if (params.value.fromnumber.length < 5 && params.value.tonumber.length < 5) {
            } else {
                console.log('--- ' + params.event + ' : ' + getTimeFormat(new Date()) + ' - > ' + params.value.fromnumber + ' ' + params.value.calltype + ' ' + params.value.tonumber);
                requestpost(options, function (err, res, body) {
                    if (err) console.log(err);
                    else {
                        if (params.event == 'completed' || params.event == 'misscall') {
                            if (arrDialState.hasOwnProperty(params.value.callrefid)) delete arrDialState[params.value.callrefid];
                            if (arrQueue.hasOwnProperty(params.value.callrefid)) delete arrQueue[params.value.callrefid];
                            if (flagEvent.hasOwnProperty(params.value.callrefid)) delete flagEvent[params.value.callrefid];
                        }
                        console.log(body);
                        // console.log(params);
                    }
                })
            }
        }
        else {
            // console.log(url);
            // console.log('--- ' + params.event + ' : ' + getTimeFormat(new Date()) + ' - > ' + params.value.extension + ' ' + params.value.status);
            requestpost(options, function (err, res, body) {
                if (err) console.log(err);
                else console.log(body);
            })
        }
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

app.post('/click2call', function (req, res) {

    let data = req.body;
    var callInfo = {
        'action': 'originate',
        'channel': data.channel,
        'context': data.context,
        'callerid': '1' + data.callerid,
        'exten': data.callerid,
        // 'callerid': data.exten,
        // 'exten': data.callerid,
        'priority': 1,
        'async': true,
        'variable': ''
    };
    // console.log(callInfo);
    ami.action(callInfo, function (err, response) {
        if (err) {
            console.log(getTimeFormat(new Date()) + ' | Error Click2Call --> ', err);
            console.log(callInfo);
            res.send(err)
            // console.log(err);
        } else {
            console.log(getTimeFormat(new Date()) + ' | Succes Click2Call --> ' + data.channel + ' - ' + data.callerid);
            // console.log(getTimeFormat(new Date())+' | Success Click2Call --> ',response);
            res.send(response);
        }

    })
})
function getTimeFormatSeconds() {
    return ((((new Date()).getTime() / 1000)).toString()).split('.')[0];
}
function debug(...logData) {
    console.log('==> DEBUG ', formatDate(), logData);
}
function formatDate(curDate = '') {
    if (curDate)
        return moment(curDate).format('YYYY-MM-DD HH:mm:ss');
    return moment().format('YYYY-MM-DD HH:mm:ss');
}
function actionAddBlacklist(req) {
    let data = req.data;
    console.log(data);
    if (typeof data != 'undefined') {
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
}

function actionRemoveBlacklist(req) {
    let data = req.data;
    if (typeof data != 'undefined') {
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
}


app.post('/callSurvey', function (req, res) {
    // res.send({ code: 500, message: "cannot transfer" })
    let params = req.body;
    // console.log(params);
    let channel = params.channel;
    let context = params.context;
    let exten = params.exten;

    let options = {
        // 'action': 'atxfer',
        'action': 'BlindTransfer',
        'channel': channel, //inbound: dstchannel - outbound: srcchannel
        'exten': exten,
        'context': context
    }

    // console.log(options)

    ami.action(options, function (err, rq) {
        // console.log('transfer');
        console.log(rq);
        if (err) {
            console.log('*** ' + getTimeFormat(new Date()) + ' Call Survey ' + channel + ' error');
            console.log(err);
            res.send({ code: 500, message: "cannot transfer", err })
        }
        else {
            console.log('*** ' + getTimeFormat(new Date()) + ' Call Survey ' + channel + ' success');
            res.send({ code: 200, message: "transfer success", rq })
        }
    })
})
function actionGetDevicePeer(peer, valGet, callback) {
    var actionInfo = {
        'action': 'command',
        'command': 'sip show peer ' + peer,
    };

    ami.action(actionInfo, function (err, res) {
        // console.log(res);
        callback(res);
    });
}
