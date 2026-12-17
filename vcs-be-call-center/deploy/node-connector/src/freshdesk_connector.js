const express = require('express');
const router = express.Router();
const app = express();
require('dotenv').config();
require('events').EventEmitter.defaultMaxListeners = Infinity;
var mysql = require('mysql');
var bodyParser = require('body-parser');
var moment = require('moment');
// Same output as the former 'btoa' package (it was only installed transitively via ari-client)
var btoa = function (str) { return Buffer.from(String(str), 'binary').toString('base64'); };
var tls = require('tls');
var fs = require('fs');
const dirFileTMP = 'freshdesk-tmp';
var http = require('http');
var port = process.env.SOCKET_FRESHDESK_PORT;
var server = require('http').createServer(app).listen(port, function () {
    console.log('listening on *:' + port);
    console.log('Time: ', getTimeFormat(new Date()));
});
var arrFreshdesk = [];
var arrCalling = [];
var arrClick2call = [];
var Freshdesk = null;
// allowEIO3: the Freshdesk app still loads the socket.io 2.x browser client
var io = require('socket.io')(server, { pingTimeout: 13000, allowEIO3: true });
app.use('/', router);
app.use(bodyParser.json()); // support json encoded bodies
app.use(bodyParser.urlencoded({ extended: true }));
app.use(express.static('assets'));
app.use(function (req, res, next) {

    // Website you wish to allow to connect
    res.setHeader('Access-Control-Allow-Origin', '*');
    res.setHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS, PUT, PATCH, DELETE');

    // Request headers you wish to allow
    res.setHeader('Access-Control-Allow-Headers', 'X-Requested-With,content-type');
    // res.setHeader('Access-Control-Allow-Credentials', true);
    next();
});
app.get('/', function (req, res) {
    console.log('----');
    res.send("Socket on");
});
var listAgentConnect = [];
app.get('/getlistagentconnect', function (req, res) {
    console.log(listAgentConnect);
    res.send({ data: JSON.stringify(listAgentConnect), code: 200 });
})
app.post('/call', async function (req, res) {
    // console.log(listAgentConnect);
    let params = req.body;
    // console.log()
    params.value.connector_server = 'voice_server_1';
    res.send({ "message": "ok", "code": 200 });
    if (params.event == 'AgentStatus') {
        let key = params.value.extension + '-' + params.value.connector_server;
        emitData(listAgentConnect[key], encodeDataToClient(params), 'changeStatusAgent');
    } else if (params.event == 'monitor2' || params.event == 'monitor3') {
        // console.log(params);
        let inqueue = "1";
        if (params.value.event == 'QueueMemberRemoved') {
            inqueue = "0";
        }
        // if(typeof params.value.stateinterface == 'undefined') console.log(params);
        if (params.value.stateinterface.match('hint') != null) {
            let data = {
                queue: params.value.queue,
                extension: getStateInterface(params.value.stateinterface),
                status: params.value.status,
                reason: params.value.pausedreason,
                paused: params.value.paused,
                inqueue: inqueue
            }
            let key = getStateInterface(params.value.stateinterface) + '-' + params.value.connector_server;
            emitData(listAgentConnect[key], encodeDataToClient(data), 'getStatusMember');
        }
    } else if (['ringing', 'answered', 'hangup', 'completed', 'misscall'].indexOf(params.event) > -1) {
        let key = params.value.extension + '-' + params.value.connector_server;
        if (typeof params.value.freshdesk != 'undefined') {
            console.log(JSON.stringify(params));
            customFreshdeskTPlus(params);
        } else {
            console.log(JSON.stringify(params));
            let key = params.value.extension + '-' + params.value.connector_server;
            if (params.value.calltype == 'InboundExtension') {
                params.value.fromnumber = checkPhoneNumber(params.value.fromnumber);
            } else {
                params.value.tonumber = checkPhoneNumber(params.value.tonumber);
            }
            if (params.event == 'ringing') {
                searchContact(params);
            }
            else if (params.event == 'answered') {
                // if(params.value.calltype == 'InboundExtension'){
                setTimeout(() => {
                    if (arrClick2call.hasOwnProperty(params.value.extension + '-' + params.value.tonumber)) {
                        arrCalling[params.value.callrefid]['ticketId'] = arrClick2call[params.value.extension + '-' + params.value.tonumber]['ticketId'];
                        console.log("AGENT CLICK TO CALL ON TICKET ---> NOT CREATE TICKET!!!");
                    } else if (typeof params.value.ticketid != 'undefined') {
                        console.log("AGENT CLICK TO CALL ON TICKET ---> NOT CREATE TICKET!!!");
                        if (!arrCalling.hasOwnProperty(params.value.callrefid)) {
                            arrCalling[params.value.callrefid] = {
                                contactId: null,
                                phone: phone,
                                extension: params.value.extension,
                                contactName: null,
                                ticketId: params.value.ticketid,
                            }
                        } else {
                            arrCalling[params.value.callrefid]['ticketId'] = params.value.ticketid;
                        }
                    } else {
                        if (params.value.connector_server == 'voice_server_1') {
                            if (params.value.calltype == 'InboundExtension') {
                                let isContact = arrCalling.hasOwnProperty(params.value.callrefid) && arrCalling[params.value.callrefid]['contactId'] != null ? true : false;
                                createTicket(params, isContact);
                            }
                        } else {
                            let isContact = arrCalling.hasOwnProperty(params.value.callrefid) && arrCalling[params.value.callrefid]['contactId'] != null ? true : false;
                            createTicket(params, isContact);
                        }

                    }
                }, 1000);
                // }
            }
            else if (params.event == 'hangup') {
                if (params.value.status == 'no_answered' && params.value.calltype == 'OutboundExtension') {
                    setTimeout(() => {
                        if (arrClick2call.hasOwnProperty(params.value.extension + '-' + params.value.tonumber)) {
                            arrCalling[params.value.callrefid]['ticketId'] = arrClick2call[params.value.extension + '-' + params.value.tonumber]['ticketId'];
                            console.log("AGENT CLICK TO CALL ON TICKET ---> NOT CREATE TICKET!!!");
                        } else if (typeof params.value.ticketid != 'undefined') {
                            console.log("AGENT CLICK TO CALL ON TICKET ---> NOT CREATE TICKET!!!");
                            if (!arrCalling.hasOwnProperty(params.value.callrefid)) {
                                arrCalling[params.value.callrefid] = {
                                    contactId: null,
                                    phone: phone,
                                    extension: params.value.extension,
                                    contactName: null,
                                    ticketId: params.value.ticketid,
                                }
                            } else {
                                arrCalling[params.value.callrefid]['ticketId'] = params.value.ticketid;
                            }
                        } else {
                            if (params.value.connector_server == 'voice_server_1') {
                                if (params.value.calltype == 'InboundExtension') {
                                    let isContact = arrCalling.hasOwnProperty(params.value.callrefid) && arrCalling[params.value.callrefid]['contactId'] != null ? true : false;
                                    createTicket(params, isContact);
                                }
                            } else {
                                let isContact = arrCalling.hasOwnProperty(params.value.callrefid) && arrCalling[params.value.callrefid]['contactId'] != null ? true : false;
                                createTicket(params, isContact);
                            }

                        }
                    }, 1000);
                }
            }
            else if (params.event == 'completed') {
                // if(params.value.calltype == 'InboundExtension'){
                setTimeout(() => {
                    if (typeof params.value.recording_name != 'undefined') {
                        // makeAttachFile(params.value.recording_name.replace('WAV','ogg') ,params.value.recording_file,params);
                        // makeAttachFile(params.value.recording_name ,params.value.recording_url,params);
                        updateTicketAttachment(params);
                    } else {
                        updateTicket(params);
                    }

                    // updateTicket(params);
                }, 1000)
                // }
            } else if (params.event == 'misscall') {
                if (params.value.calltype == 'OutboundExtension') {
                    setTimeout(() => {
                        updateTicket(params);
                    }, 1000)
                }
                // delete arrCalling[params.value.callrefid];
            }
        }
        console.log('--- ', params.event, params.value.calltype, 'from', params.value.fromnumber, 'to', params.value.tonumber);
        emitData(listAgentConnect[key], encodeDataToClient(params), 'callEvent');
    } else if (['abandon'].indexOf(params.event) > -1) {
        let key = params.value.queue + '-' + params.value.connector_server;
        if (arrFreshdeskCustom.hasOwnProperty(key)) {
            createTicketAbandon(params);
        }
        // if(['25008'].indexOf(params.value.queue) >-1 ){
        //   createTicketAbandon(params);
        // }
    }

    // }
});
app.get('/reload-config', function (req, res) {
    getListConfigFreshdesk();
    res.send({ "message": "ok", "code": 200 });
});
io.sockets.on('connection', function (socket) {
    console.log('***' + getTimeFormat(new Date()) + '----- Client connect ' + socket.id + '-----------');
    socket.emit('connected', { message: 'connected socket', code: 200 });
    // io.sockets.connected[socket.id].emit('connected', { message: 'connected socket', code: 200 });
    socket.on('ticket_clicktocall', function (data) {

    });
    socket.on('userConnectv2', async function (data) {
        let flag = true;
        // console.log(data);
        if (typeof data.api_key != 'undefined' && data.api_key != null) {
            // let fresh = new Freshdesk('https://mjtekdev.freshdesk.com', 'M1BOSmxlQWUyaDFrZU9YQUJXbg==');
            // fresh.filterContacts('phone=0365002405', function (err, data, extra) {
            //   console.log(err || data);
            // });


            // searchContact({
            //   "object":"call",
            //   "event":"ringing",
            //   "value":{
            //     "calltype":"InboundExtension",
            //     "connector_server":"voice_server_1",
            //     "extension":"3030",
            //     "fromnumber":"0365002405",
            //     "tonumber":"3030",
            //     "callrefid":"5454545454.1234",
            //     "agentId":"665001",
            //     "queue":"23050",
            //     "did":"19001238"
            //   }
            // });
            // arrFreshdesk[data.connector_server+'-'+data.extension]['freshdesk'].filterContacts('phone=0365002405', function (err, data, extra) {
            //   console.log(err || data);
            // });

            // console.log(arrFreshdesk[data.connector_server+'-'+data.extension]);
        }
        if (typeof data.extension === 'undefined' || data.extension == null || data.extension == "") {
            socket.emit('room', { message: 'Invalid parameters', code: 402 });
            return;
        }
        if (typeof data.connector_server === 'undefined') {
            socket.emit('room', { message: 'Invalid parameters', code: 402 });
            return;
        }
        let key = data.extension + '-' + data.connector_server;
        listAgentConnect[key] = [socket.id];
        arrFreshdesk[data.extension + '-' + data.connector_server] = {
            user_id: data.freshdesk_user_id,
            user_name: data.freshdesk_user_name,
            api_domain: data.api_domain,
            api_key: data.api_key,
            queues_config: data.queues_config || {}
        }
        // if (!listAgentConnect.hasOwnProperty(key)) {
        //   listAgentConnect[key] = [socket.id];
        // }
        // else {
        //   listAgentConnect[key].push(socket.id);
        // }
        if (flag) {
            console.log('* ' + getTimeFormat(new Date()) + ' | Agent ' + data.extension + ' logged in' + 'socketID ' + socket.id);
            // console.log(listAgentConnect);
            emitData(listAgentConnect[key], { message: 'Agent connected in room', code: 200 }, 'room');
        }
        else {
            if (socket.connected) {
                socket.emit('room', { message: 'Invalid parameters', code: 402 });
            }
        }
    })
    socket.on('agentClick2call', function (data) {
        console.log('*** ' + getTimeFormat(new Date()) + ' | ' + data.extension, 'click2call to', replacePhone(data.phone));
        if (data.ticketId != null) {
            console.log('AGENT', data.extension, 'CLICKTOCALL WITH TICKETID:', data.ticketId);
            arrClick2call[data.extension + '-' + replacePhone(data.phone)] = { ticketId: data.ticketId };
        }

    })
    socket.on('click2callInfo', function (data) {
        arrClick2call[data.extension + '-' + replacePhone(data.phone)] = { ticketId: data.ticketId };
    });
    socket.on('disconnect', function (data) {
        Object.keys(listAgentConnect).forEach(listSocket => {
            if (listAgentConnect[listSocket].indexOf(socket.id) > -1) {
                console.log('----------> ', listSocket, data);
            }
        });
    })
    socket.on('logData', function (data) {
        console.log('logData');
        logData(data);
    })
    socket.on('logout', function (data) {
        let key = data.extension + '-' + data.connector_server;
        if (listAgentConnect.hasOwnProperty(key)) delete listAgentConnect[key];
        console.log('* ' + getTimeFormat(new Date()) + ' | Agent ' + data.extension + ' logged out');
        // console.log(listAgentConnect);
    })
})
function emitData(idSocket, params, type) {
    if (typeof type != 'undefined' && typeof params != 'undefined' && typeof idSocket != 'undefined') {
        for (let i = 0; i < idSocket.length; i++) {
            if (io.sockets.sockets.has(idSocket[i])) {
                console.log('EMIT DATA TO SOCKET ', idSocket[i], type);
                io.sockets.sockets.get(idSocket[i]).emit(type, params)
            } else {
                // console.log('______________ NOT FOUND _____________ ',idSocket[i]);
                idSocket.splice(i, 1);
            }
        }

    }
}
function formatTime(val) {
    if (val < 10) {
        val = "0" + val;
    }
    return val;
}
function getTimeFormat(today) {
    return formatTime(today.getHours()) + ':' + formatTime(today.getMinutes()) + ' ' + formatTime(today.getDate()) + "-" + formatTime(today.getMonth() + 1) + "-" + formatTime(today.getFullYear());
}

function searchContact(params) {
    let key = params.value.extension + '-' + params.value.connector_server;
    if (arrFreshdesk.hasOwnProperty(key)) {
        let index = arrFreshdesk[key];
        let _baseAPIUrl = index.api_domain;
        let _baseAPIKey = index.api_key;
        console.log(_baseAPIUrl, _baseAPIKey);
        let phone = (params.value.calltype == 'InboundExtension') ? checkPhoneNumber(params.value.fromnumber) : checkPhoneNumber(params.value.tonumber);
        if (!arrCalling.hasOwnProperty(params.value.callrefid)) {
            arrCalling[params.value.callrefid] = {
                contactId: null,
                phone: phone,
                extension: params.value.extension,
                contactName: null,
                ticketId: null,
            }
        }
        let options = {
            method: 'get',
            body: {
            },
            json: true,
            url: _baseAPIUrl + "api/v2/contacts?phone=" + phone,
            rejectUnauthorized: false,
            headers: {
                "Authorization": "Basic " + _baseAPIKey,
                "Content-Type": "application/json"
            }
        }
        let requestpost = require('@cypress/request');
        requestpost(options, function (err, res, body) {
            if (err) {
                console.log('ERROR SEARCH CONTACT ---->', phone, err);
            } else {
                // console.log(res);
                let contactName = null;
                let contactId = null;
                console.log('REQUEST SEARCH CONTACT SUCCESS', body);
                if (typeof body != 'undefined' && body != null && body.length > 0) {
                    let data = body[0];
                    contactName = data.name;
                    contactId = data.id;
                    console.log('RESPONSE SEARCH CONTACT ---->', data.name, phone);
                } else {
                    console.log('RESPONSE SEARCH CONTACT ----> NULL', phone, body);
                }
                if (arrCalling.hasOwnProperty(params.value.callrefid)) {
                    arrCalling[params.value.callrefid].contactId = contactId;
                    arrCalling[params.value.callrefid].contactName = contactName;
                    params.value.contactName = contactName;
                    emitData(listAgentConnect[key], encodeDataToClient(params), 'ringing2');
                } else {
                    console.log('ERROR SEARCH CONTACT ----> NOT FOUND CALLID', params.value.callrefid);
                }

            }
        })
    }
}
function createTicket(params, isContact) {
    let key = params.value.extension + '-' + params.value.connector_server;
    let index = arrFreshdesk[key];
    let flag = false;
    if (arrFreshdesk.hasOwnProperty(key) && arrCalling.hasOwnProperty(params.value.callrefid)) {
        let _baseAPIUrl = index.api_domain,
            _baseAPIKey = index.api_key,
            requestpost = require('@cypress/request');
        if (isContact) {
            console.log("Có contact -> Tạo ticket");
            flag = true;
            let contactName = arrCalling[params.value.callrefid]['contactName'];
            // let subject = (params.value.calltype == 'OutboundExtension') ? 'Cuộc gọi đi - từ ' + params.value.extension + ' đến ' + contactName : 'Cuộc gọi vào - từ ' + contactName + ' đến ' + params.value.extension,
            let subject = (params.value.calltype == 'OutboundExtension') ? 'Outbound Call - From ' + params.value.extension + ' To ' + contactName : 'Inbound Call - from ' + contactName + ' to ' + params.value.extension,
                output = {
                    subject: subject,
                    status: 2,
                    priority: 1,
                    description: subject,
                    responder_id: parseInt(index.user_id),
                    name: arrCalling[params.value.callrefid]['contactName'],
                    phone: arrCalling[params.value.callrefid]['phone'],
                    tags: ['CTI'],
                    source: 3
                };
            output['name'] = arrCalling[params.value.callrefid]['contactName'];
            output['requester_id'] = parseInt(arrCalling[params.value.callrefid]['contactId']);
            let options = {
                method: 'post',
                body: output,
                json: true,
                url: _baseAPIUrl + "api/v2/tickets",
                rejectUnauthorized: false,
                headers: {
                    "Authorization": "Basic " + _baseAPIKey,
                    "Content-Type": "application/json"
                }
            }
            console.log(output);
            requestpost(options, function (err, res, body) {
                if (err) {
                    console.log('ERROR CREATE TICKET ---->', params.value.extension, err);
                } else {
                    console.log(JSON.parse(JSON.stringify(body)));
                    console.log('CREATE TICKET SUCCESS: TICKET ID ', body['id']);
                    arrCalling[params.value.callrefid]['ticketId'] = body['id'];
                    console.log({ status: 'success', message: 'Phiếu #' + body['id'] + ' vừa được tạo bởi CTI' }, 'messageBox' + index.user_id);
                    // emitData(listAgentConnect[key], encodeDataToClient({status:'success',message:'Phiếu #'+body['id']+' vừa được tạo bởi CTI'}), 'messageBox'+index.user_id);
                    emitData(listAgentConnect[key], encodeDataToClient({ status: 'success', message: 'Ticket #' + body['id'] + ' was just created by CTI' }), 'messageBox' + index.user_id);
                    emitData(listAgentConnect[key], encodeDataToClient({ status: 'success', message: body['id'] }), 'ticketBox' + index.user_id);
                }
            });
        }
        else {
            console.log("Chưa có contact -> Tạo contact -> Tạo ticket");
            // let contactName = 'Chưa xác định ('+arrCalling[params.value.callrefid]['phone']+')';
            let contactName = 'Unknown (' + arrCalling[params.value.callrefid]['phone'] + ')';
            outputContact = {
                name: contactName,
                email: arrCalling[params.value.callrefid]['phone'] + '@freshdesk.com',
                phone: arrCalling[params.value.callrefid]['phone'],
                mobile: arrCalling[params.value.callrefid]['phone']
            };
            let optionsContact = {
                method: 'post',
                body: outputContact,
                json: true,
                url: _baseAPIUrl + "api/v2/contacts",
                rejectUnauthorized: false,
                headers: {
                    "Authorization": "Basic " + _baseAPIKey,
                    "Content-Type": "application/json"
                }
            }
            requestpost(optionsContact, function (err, res, body) {
                if (err) {
                    console.log('ERROR CREATE CONTACT ---->', arrCalling[params.value.callrefid]['phone'], err);
                } else {
                    console.log('CREATE CONTACT SUCCESS:', JSON.stringify(body));
                    arrCalling[params.value.callrefid]['contactId'] = body.id;
                    arrCalling[params.value.callrefid]['contactName'] = contactName;
                    createTicket(params, true);
                }
            });
        }
        // if(arrCalling[params.value.callrefid]['contactId'] != null){ // tồn tại contact: tạo ticket


        // }
        // else{ // chưa tồn tại contact

        // }

    }
}
function updateTicket(params) {
    let key = params.value.extension + '-' + params.value.connector_server;
    let index = arrFreshdesk[key];
    if (arrFreshdesk.hasOwnProperty(key) && arrCalling.hasOwnProperty(params.value.callrefid)) {
        if (arrCalling[params.value.callrefid]['ticketId'] != null) {

            let requestpost = require('@cypress/request'),
                _baseAPIUrl = index.api_domain,
                _baseAPIKey = index.api_key,
                // subject = "<div><p>"+"<h4><u>Chi tiết cuộc gọi</u></h4>"+"<b>Số gọi</b> : "+params.value.fromnumber+"<br/>"+"<b>Số nhận</b> : "+params.value.tonumber;
                subject = "<div><p>" + "<h4><u>Call details</u></h4>" + "<b>Caller</b> : " + params.value.fromnumber + "<br/>" + "<b>Called</b> : " + params.value.tonumber;
            if (params.value.calltype == 'InboundExtension') {
                // let qName = arrFreshdesk[key]['queues_config']
                let qName = arrFreshdesk[key]['queues_config'].hasOwnProperty(params.value.queue.toString()) ? arrFreshdesk[key]['queues_config'][params.value.queue.toString()] + ' (' + params.value.queue + ')' : params.value.queue;
                subject += "<br/>" + "<b>Inbound queue</b> : " + qName + "<br/>" + "<b>DID</b> : " + params.value.did;
            }
            subject += "<br/>" + "<b>Call status</b> : " + params.value.status + "<br/>" + "<b>Talk time</b> : " + params.value.billsec + " seconds<br/>" + "</p></div>";
            if (params.value.status == "ANSWERED") {
                subject += "<div>" + "<h5>Recording</h5>" + "<audio controls='controls' id='file-record-call'><source src='" + params.value.recording_file + "' type='audio/wav'></audio></div>"
            }
            // let fileName = params.value.recording_name.replace('WAV','ogg');
            setTimeout(() => {
                let output = {
                    "body": subject,
                    "user_id": parseInt(index.user_id),
                    "private": true,
                    // "attachments[]": {
                    //     "value": fs.createReadStream(`${dirFileTMP}/${fileName}`),
                    //     "options":{
                    //       'filename': fileName,
                    //       'contentType': 'audio/ogg'
                    //     }
                    // }
                };
                // console.log(output);
                // console.log(output.attachments[0].content);
                let options = {
                    method: 'post',
                    body: (output),
                    // 'formData': {
                    //   'body': subject,
                    //   'user_id': parseInt(index.user_id),
                    //   // 'private': true,  
                    //   'attachments[]': {
                    //       'value': fs.createReadStream(`${dirFileTMP}/${fileName}`),
                    //       'options':{
                    //         'filename': fileName,
                    //         'contentType': 'audio/ogg'
                    //       }
                    //   }
                    // },
                    json: true,
                    url: _baseAPIUrl + "api/v2/tickets/" + arrCalling[params.value.callrefid]['ticketId'] + "/notes",
                    rejectUnauthorized: false,
                    headers: {
                        "Authorization": "Basic " + _baseAPIKey,
                        "Content-Type": "application/json",
                        // "Content-Type":"multipart/form-data"
                    }
                }
                try {
                    requestpost(options, function (err, res, body) {
                        if (err) {
                            console.log('ERROR UPDATE TICKET ---->', params.value.extension, err);
                        } else {
                            console.log(body);
                            console.log('UPDATE TICKET SUCCESS', arrCalling[params.value.callrefid]['ticketId']);
                            // emitData(listAgentConnect[key], encodeDataToClient({status:'success',message:'Phiếu #'+arrCalling[params.value.callrefid]['ticketId']+' vừa được cập nhật bởi CTI'}), 'messageBox'+index.user_id);
                            emitData(listAgentConnect[key], encodeDataToClient({ status: 'success', message: 'Ticket #' + arrCalling[params.value.callrefid]['ticketId'] + ' was just updated by CTI' }), 'messageBox' + index.user_id);
                            setTimeout(() => {
                                delete arrCalling[params.value.callrefid];
                                if (arrClick2call.hasOwnProperty(params.value.extension + '-' + params.value.tonumber)) delete arrClick2call[params.value.extension + '-' + params.value.tonumber];
                            }, 500)
                        }
                    });
                } catch (err) {
                    console.log(err);
                }

            }, 1000);


        } else {
            console.log('CAN NOT UPDATE TICET: NOT FOUND TICKETID');
        }
    }
}
function updateTicketAttachment(params) {
    let key = params.value.extension + '-' + params.value.connector_server;
    let index = arrFreshdesk[key];
    if (arrFreshdesk.hasOwnProperty(key) && arrCalling.hasOwnProperty(params.value.callrefid)) {
        if (arrCalling[params.value.callrefid]['ticketId'] != null) {

            let requestpost = require('@cypress/request'),
                _baseAPIUrl = index.api_domain,
                _baseAPIKey = index.api_key,
                // subject = "<div><p>"+"<h4><u>Chi tiết cuộc gọi</u></h4>"+"<b>Số gọi</b> : "+params.value.fromnumber+"<br/>"+"<b>Số nhận</b> : "+params.value.tonumber;
                subject = "<div><p>" + "<h4><u>Call details</u></h4>" + "<b>Caller</b> : " + params.value.fromnumber + "<br/>" + "<b>Called</b> : " + params.value.tonumber;
            if (params.value.calltype == 'InboundExtension') {
                // let qName = arrFreshdesk[key]['queues_config']
                let qName = arrFreshdesk[key]['queues_config'].hasOwnProperty(params.value.queue.toString()) ? arrFreshdesk[key]['queues_config'][params.value.queue.toString()] + ' (' + params.value.queue + ')' : params.value.queue;
                subject += "<br/>" + "<b>Inbound queue</b> : " + qName + "<br/>" + "<b>DID</b> : " + params.value.did;
            }
            subject += "<br/>" + "<b>Call status</b> : " + params.value.status + "<br/>" + "<b>Talk time</b> : " + params.value.billsec + " seconds<br/>" + "</p></div>";
            if (params.value.status == "ANSWERED") {
                subject += "<div>" + "<h5>Recording</h5>" + "<audio controls='controls' id='file-record-call'><source src='" + params.value.recording_file + "' type='audio/wav'></audio></div>"
            }
            // let fileName = params.value.recording_name.replace('WAV','ogg');
            let fileName = params.value.recording_name;
            setTimeout(() => {
                // let output = {
                //   "body": subject,
                //   "user_id": parseInt(index.user_id),
                //   "private": true,  
                //   "attachments[]": {
                //       "value": fs.createReadStream(`${dirFileTMP}/${fileName}`),
                //       "options":{
                //         'filename': fileName,
                //         'contentType': 'audio/ogg'
                //       }
                //   }
                // };
                // console.log(output);
                // console.log(output.attachments[0].content);
                let options = {
                    method: 'post',
                    // body: (output),
                    'formData': {
                        'body': subject,
                        'user_id': parseInt(index.user_id),
                        // 'private': true,  
                        'attachments[]': {
                            // 'value': fs.createReadStream(`${dirFileTMP}/${fileName}`),
                            'value': fs.createReadStream(`${params.value.recording_url}`),
                            'options': {
                                'filename': params.value.recording_name,
                                'contentType': 'audio/wav'
                            }
                        }
                    },
                    // json: true,
                    url: _baseAPIUrl + "api/v2/tickets/" + arrCalling[params.value.callrefid]['ticketId'] + "/notes",
                    rejectUnauthorized: false,
                    headers: {
                        "Authorization": "Basic " + _baseAPIKey,
                        // "Content-Type": "application/json",
                        "Content-Type": "multipart/form-data"
                    }
                }
                try {
                    requestpost(options, function (err, res, body) {
                        if (err) {
                            console.log('ERROR UPDATE TICKET ---->', params.value.extension, err);
                        } else {
                            console.log(body);
                            console.log('UPDATE TICKET SUCCESS', arrCalling[params.value.callrefid]['ticketId']);
                            // emitData(listAgentConnect[key], encodeDataToClient({status:'success',message:'Phiếu #'+arrCalling[params.value.callrefid]['ticketId']+' vừa được cập nhật bởi CTI'}), 'messageBox'+index.user_id);
                            emitData(listAgentConnect[key], encodeDataToClient({ status: 'success', message: 'Ticket #' + arrCalling[params.value.callrefid]['ticketId'] + ' was just updated by CTI' }), 'messageBox' + index.user_id);
                            setTimeout(() => {
                                delete arrCalling[params.value.callrefid];
                                if (arrClick2call.hasOwnProperty(params.value.extension + '-' + params.value.tonumber)) delete arrClick2call[params.value.extension + '-' + params.value.tonumber];
                            }, 500)
                        }
                    });
                } catch (err) {
                    console.log(err);
                }

            }, 1000);


        } else {
            console.log('CAN NOT UPDATE TICET: NOT FOUND TICKETID');
        }
    }
}
function getStateInterface(stateinterface) {
    let extension = stateinterface.split(':');
    if (extension.length > 0) {
        // console.log(extension);
        extension = extension[1].split('@');
        if (extension.length >= 0) {
            return extension[0];
        }
    }

    return null;
    // }
}
function encodeDataToClient(data) {
    return Buffer.from(JSON.stringify(data)).toString('base64');
}
// test();



function logData(dataLog) {
    dataLog = formatDate() + ' --> ' + (typeof dataLog == 'object' ? JSON.stringify(dataLog) : dataLog);
    fs.appendFileSync('logs/asa-logs-at-' + (moment().format('YYYYMMDD')) + '.txt', dataLog + '\n', function (err) {
        if (err) {
            // console.log('err: ', err);
        };
    });
}
function formatDate(curDate = '') {
    if (curDate)
        return moment(curDate).format('YYYY-MM-DD HH:mm:ss');
    return moment().format('YYYY-MM-DD HH:mm:ss');
}
function replacePhone(p) {
    var digits = p.replace(/[()-]/gi, '');
    return digits
}
function checkPhoneNumber(phone) {
    if (phone.length > 7) {
        let prefix = phone.substring(0, 2);
        if (prefix == '84') {
            return phone = '0' + phone.substring(2, phone.length);
        }
    }
    return phone;
}

setTimeout(() => {
    // makeAttachFile("20240626-140417-out-0379275712-1719385457.245-6789.ogg",'https://rec-mipbx07.mipbx.vn/cvf.php?f=MjAyNC8wNi8yNi8yMDI0MDYyNi0xNDA0MTctb3V0LTAzNzkyNzU3MTItMTcxOTM4NTQ1Ny4yNDUtNjc4OS5XQVY=')
    // let output = {
    //   body: 'test',
    //   user_id: parseInt(index.user_id),
    //   attachments: 
    //     [{
    //       content: ,
    //       filename: params.value.recording_name,
    //       content_type: 'audio/wav',
    //       datatype: 'audio/wav',
    //     }]

    // };
    // let options = {
    //   method: 'post',
    //   formData: {
    //     'body':'test',
    //     'attachments[]': {
    //       'value':fs.createReadStream(`${dirFileTMP}/20240626-134216-out-0379275712-1719384136.198-6789.WAV`),
    //       'options':{
    //         'filename': '20240626-134216-out-0379275712-1719384136.198-6789.WAV',
    //         'contentType': 'audio/wav'
    //       }
    //     }
    //   },
    //   // json: true,
    //   url: "https://mitek123.freshdesk.com/api/v2/tickets/214/reply",
    //   rejectUnauthorized: false,
    //   headers: {
    //     "Authorization": "Basic SmZrNndMZFJLMm1kMEZudFRUYlU=",
    //     // "Content-Type": "application/json"
    //     "Content-Type":"multipart/form-data"
    //     // "Content-Type":"application/x-www-form-urlencoded"
    //   }
    // }
    // let requestpost = require('@cypress/request');
    // requestpost(options, function (err, res, body) {
    //   if(err){
    //     // console.log('ERROR SEARCH CONTACT ---->',phone,err); 
    //     console.log(err);
    //   }else{
    //     console.log(body);


    //   }
    // })
    // console.log(fs.createReadStream(`${dirFileTMP}/20240626-134216-out-0379275712-1719384136.198-6789.WAV`));
    // makeAttachFile("20240626-142500-out-0379275712-1719386700.275-6789.WAV",'https://rec-mipbx07.mipbx.vn/2024/06/26/20240626-142500-out-0379275712-1719386700.275-6789.WAV')
}, 1000);
function makeAttachFile(fileName, fileURL, params) {
    let requestpost = require('@cypress/request');
    const file = fs.createWriteStream(`${dirFileTMP}/${fileName}`);
    requestpost(fileURL)
        .pipe(file)
        .on('finish', () => {
            console.log('OK');
            updateTicketAttachment(params);
            return true;
        })
        .on('error', (err) => {
            fs.unlink(`${dirFileTMP}/${fileName}`, () => console.log('ERROR', err));
            return false;
        });
}

// const arrFreshdeskCustom = {
//   '101-voice_server_6': {
//     email: 'sab.p01@t-plus.vn',
//     name: 'SAB Phone Agent 01',
//     id: '153026145855',
//     extension: '101'
//   },
//   '102-voice_server_6': {
//     email: 'sab.p02@t-plus.vn',
//     name: 'SAB Phone Agent 02',
//     id: '153026145863',
//     extension: '102'
//   }
// }
var arrFreshdeskCustom = {};
getListConfigFreshdesk();
function getListConfigFreshdesk() {
    let requestpost = require('@cypress/request');
    let options = {
        method: 'get',
        body: {
        },
        json: true,
        url: process.env.BE_IMAGE,
        rejectUnauthorized: false,
        headers: {
            "x-api-key": process.env.API_KEY_INTERNAL
        }
    }
    requestpost(options, function (err, res, body) {
        if (err) {
            console.log('ERROR', JSON.stringify(err));
        } else {

            arrFreshdeskCustom = body;
            console.log('arrFreshdeskCustom -====================>', arrFreshdeskCustom);
        }
    })
}
function customFreshdeskTPlus(params) {
    console.log('VAO DAY ');
    let key = params.value.extension + '-' + params.value.connector_server;
    if (arrFreshdeskCustom.hasOwnProperty(key)) {
        if (params.event == 'ringing') {
            searchContactCustom(params);
        }
        else if (params.event == 'answered') {
            setTimeout(() => {
                if (arrClick2call.hasOwnProperty(params.value.extension + '-' + params.value.tonumber)) {
                    arrCalling[params.value.callrefid]['ticketId'] = arrClick2call[params.value.extension + '-' + params.value.tonumber]['ticketId'];
                    console.log("AGENT CLICK TO CALL ON TICKET ---> NOT CREATE TICKET!!!");
                } else if (typeof params.value.ticketid != 'undefined') {
                    console.log("AGENT CLICK TO CALL ON TICKET ---> NOT CREATE TICKET!!!");
                    if (!arrCalling.hasOwnProperty(params.value.callrefid)) {
                        arrCalling[params.value.callrefid] = {
                            contactId: null,
                            phone: phone,
                            extension: params.value.extension,
                            contactName: null,
                            ticketId: params.value.ticketid,
                        }
                    } else {
                        arrCalling[params.value.callrefid]['ticketId'] = params.value.ticketid;
                    }
                } else {
                    let isContact = arrCalling.hasOwnProperty(params.value.callrefid) && arrCalling[params.value.callrefid]['contactId'] != null ? true : false;


                    if (isContact) {
                        createTicketCustom(params);
                    }
                    else {
                        createContactAndTicketCustom(params);
                    }
                }
            }, 2000);
        }
        else if (params.event == 'misscall' && params.value.calltype == 'OutboundExtension') {
            createTicketOutboudMissCall(params);
        }
        else if (params.event == 'completed') {
            if (arrCalling.hasOwnProperty(params.value.callrefid)) {
                if (arrCalling[params.value.callrefid]['ticketId'] != null) {
                    updateTicketCustom(params);
                } else {
                    console.log('CAN NOT UPDATE TICET: NOT FOUND TICKETID');
                }
            } else {
                console.log('CAN NOT UPDATE TICET: NOT FOUND ARR CALLIING');
            }

        }
        // emitData(listAgentConnect[key], encodeDataToClient(params), 'callEvent');
    }

}

function searchContactCustom(params) {
    let key = params.value.extension + '-' + params.value.connector_server;
    let phone = params.value.calltype == 'InboundExtension' ? params.value.fromnumber : params.value.tonumber;
    phone = phone.replace(/^(0|84)/, "+84");
    if (!arrCalling.hasOwnProperty(params.value.callrefid)) {
        arrCalling[params.value.callrefid] = {
            contactId: null,
            phone: phone,
            extension: params.value.extension,
            contactName: null,
            ticketId: null,
        }
    }
    let options = {
        method: 'get',
        body: {
        },
        json: true,
        url: arrFreshdeskCustom[key]['domain'] + "api/v2/contacts?mobile=" + encodeURIComponent(phone),
        rejectUnauthorized: false,
        headers: {
            "Authorization": "Basic " + arrFreshdeskCustom[key]['apikey'],
            "Content-Type": "application/json"
        }
    }
    let requestpost = require('@cypress/request');
    requestpost(options, function (err, res, body) {
        if (err) {
            console.log('ERROR SEARCH CONTACT ---->', phone, err);
        } else {
            let contactName = null;
            let contactId = null;
            console.log('REQUEST SEARCH CONTACT SUCCESS', body);
            if (typeof body != 'undefined' && body != null && body.length > 0) {
                let data = body[0];
                contactName = data.name;
                contactId = data.id;
                console.log('RESPONSE SEARCH CONTACT ---->', data.name, phone);
            } else {
                console.log('RESPONSE SEARCH CONTACT ----> NULL', phone, body);
            }
            if (arrCalling.hasOwnProperty(params.value.callrefid)) {
                arrCalling[params.value.callrefid].contactId = contactId;
                arrCalling[params.value.callrefid].contactName = contactName;
                params.value.contactName = contactName;
                emitData(listAgentConnect[key], encodeDataToClient(params), 'ringing2');
            }
        }
    });
}

function createTicketCustom(params) {
    let key = params.value.extension + '-' + params.value.connector_server;
    let index = arrFreshdesk[key];
    let user_id = arrFreshdeskCustom[key]['id'],
        user_email = arrFreshdeskCustom[key]['email'],
        requestpost = require('@cypress/request');
    console.log("Có contact -> Tạo ticket");
    flag = true;
    // let splitDate = params.value.calldate.split(' ');
    // let splitTime = splitDate[1].split(':');
    let tags = params.value.calltype == 'OutboundExtension' ? ['Outgoing'] : ['Incoming'];
    let contactName = arrCalling[params.value.callrefid]['contactName'];
    let subject = (params.value.calltype == 'OutboundExtension') ? 'Outbound Call - From ' + params.value.extension + ' To ' + contactName : 'Inbound Call - from ' + contactName + ' to ' + params.value.extension;
    if (params.value.calltype == 'OutboundExtension') {
        subject = `Outbound Call - From ${params.value.extension} to ${contactName}`;
    } else {
        subject = `Inbound Call - From ${contactName} to ${params.value.extension}`;
        if (params.value.queue != null && arrFreshdeskCustom[key]['queue_config'].hasOwnProperty(params.value.queue)) {
            let queueName = arrFreshdeskCustom[key]['queue_config'][params.value.queue];
            subject = `Inbound Call - From ${contactName} to queue ${queueName} extension ${params.value.extension}`;
        }
    }
    let output = {
        subject: subject,
        status: 2,
        priority: 1,
        description: subject,
        // responder_id: parseInt(user_id),
        // responder_id: parseInt(adminID),
        name: arrCalling[params.value.callrefid]['contactName'],
        phone: arrCalling[params.value.callrefid]['phone'],
        tags: tags,
        source: 3,
        group_id: parseInt(arrFreshdeskCustom[key]['fd_groupid']),
    };
    output['name'] = arrCalling[params.value.callrefid]['contactName'];
    output['requester_id'] = parseInt(arrCalling[params.value.callrefid]['contactId']);
    if (params.value.connector_server == 'voice_server_6') {
        output['type'] = 'Test System';
    }
    // if (params.value.freshdesk == 'freshdesk') {
        output['custom_fields'] = {
            cf_record_type: 'Voice',
            cf_ext: params.value.extension,
            cf_phone_agent: user_email,
            // cf_collaborator: arrFreshdeskCustom[key]['name'],
            // cf_original_date: splitDate[0],
            // cf_hour: splitTime[0],
            // cf_minute: splitTime[1],
            // cf_second: splitTime[2],
        };
    // }
    if (typeof params.value.connector_server != 'undefined' && params.value.connector_server == 'voice_server_6') {
        delete output['custom_fields'];
        delete output['group_id'];
    }
    let options = {
        method: 'post',
        body: output,
        json: true,
        url: arrFreshdeskCustom[key]['domain'] + "api/v2/tickets",
        rejectUnauthorized: false,
        headers: {
            "Authorization": "Basic " + arrFreshdeskCustom[key]['apikey'],
            "Content-Type": "application/json"
        }
    }
    console.log(output);
    requestpost(options, function (err, res, body) {
        if (err) {
            console.log('ERROR CREATE TICKET ---->', params.value.extension, err);
        } else {
            let responseData = JSON.parse(JSON.stringify(body));
            if (responseData.hasOwnProperty('errors')) {
                console.log('CREATE TICKET ERROR: ');
                console.log(responseData);
            } else {
                console.log(responseData);
                console.log('CREATE TICKET SUCCESS: TICKET ID ', body['id']);
                arrCalling[params.value.callrefid]['ticketId'] = body['id'];
                console.log({ status: 'success', message: 'Phiếu #' + body['id'] + ' vừa được tạo bởi CTI' }, 'messageBox' + user_id);
                emitData(listAgentConnect[key], encodeDataToClient({ status: 'success', message: 'Ticket #' + body['id'] + ' was just created by CTI' }), 'messageBox' + index.user_id);
                emitData(listAgentConnect[key], encodeDataToClient({ status: 'success', message: body['id'] }), 'ticketBox' + user_id);
            }
        }
    });
}

function createContactAndTicketCustom(params) {
    let phone = params.value.calltype == 'InboundExtension' ? params.value.fromnumber : params.value.tonumber;
    phone = phone.replace(/^(0|84)/, "+84");
    let key = params.value.extension + '-' + params.value.connector_server;
    let index = arrFreshdesk[key];
    let user_id = arrFreshdeskCustom[key]['id'],
        user_email = arrFreshdeskCustom[key]['email'],
        requestpost = require('@cypress/request');
    console.log("Chưa có contact -> Tạo contact -> Tạo ticket");
    // let contactName = 'Chưa xác định ('+arrCalling[params.value.callrefid]['phone']+')';
    // let contactName = arrCalling[params.value.callrefid]['phone'];
    let contactName = phone;
    outputContact = {
        name: contactName,
        // email: arrCalling[params.value.callrefid]['phone'],
        // phone: arrCalling[params.value.callrefid]['phone'],
        mobile: phone
    };
    let optionsContact = {
        method: 'post',
        body: outputContact,
        json: true,
        url: arrFreshdeskCustom[key]['domain'] + "api/v2/contacts",
        rejectUnauthorized: false,
        headers: {
            "Authorization": "Basic " + arrFreshdeskCustom[key]['apikey'],
            "Content-Type": "application/json"
        }
    }
    requestpost(optionsContact, function (err, res, body) {
        if (err) {
            console.log('ERROR CREATE CONTACT ---->', phone, err);
        } else {
            console.log('CREATE CONTACT SUCCESS:', JSON.stringify(body));
            if (!arrCalling.hasOwnProperty(params.value.callrefid)) {
                arrCalling[params.value.callrefid] = {
                    contactId: body.id,
                    phone: phone,
                    extension: params.value.extension,
                    contactName: body.name,
                    ticketId: null,
                }
            } else {
                arrCalling[params.value.callrefid]['contactId'] = body.id;
                arrCalling[params.value.callrefid]['contactName'] = body.name;
            }

            console.log("Có contact -> Tạo ticket");
            flag = true;
            let tags = params.value.calltype == 'OutboundExtension' ? ['Outgoing'] : ['Incoming'];
            let contactName = arrCalling[params.value.callrefid]['contactName'];
            let subject = (params.value.calltype == 'OutboundExtension') ? 'Outbound Call - From ' + params.value.extension + ' To ' + contactName : 'Inbound Call - from ' + contactName + ' to ' + params.value.extension;
            if (params.value.calltype == 'OutboundExtension') {
                subject = `Outbound Call - From ${params.value.extension} to ${contactName}`;
            } else {
                subject = `Inbound Call - From ${contactName} to ${params.value.extension}`;
                if (params.value.queue != null && arrFreshdeskCustom[key]['queue_config'].hasOwnProperty(params.value.queue)) {
                    let queueName = arrFreshdeskCustom[key]['queue_config'][params.value.queue];
                    subject = `Inbound Call - From ${contactName} to queue ${queueName} extension ${params.value.extension}`;
                }
            }
            let output = {
                subject: subject,
                status: 2,
                priority: 1,
                description: subject,
                // responder_id: parseInt(user_id),
                // responder_id: parseInt(adminID),
                name: arrCalling[params.value.callrefid]['contactName'],
                phone: arrCalling[params.value.callrefid]['phone'],
                tags: tags,
                source: 3,
                group_id: arrFreshdeskCustom[key]['fd_groupid'],
            };
            output['name'] = arrCalling[params.value.callrefid]['contactName'];
            output['requester_id'] = parseInt(arrCalling[params.value.callrefid]['contactId']);
            if (params.value.connector_server == 'voice_server_6') {
                output['type'] = 'Test System';
            }
            // if (params.value.freshdesk == 'freshdesk') {
            output['custom_fields'] = {
                cf_record_type: 'Voice',
                cf_ext: params.value.extension,
                cf_phone_agent: user_email,
                // cf_collaborator: arrFreshdeskCustom[key]['name'],
            };
            // }
            if (params.value.connector_server == 'voice_server_6') {
                delete output['custom_fields'];
            }
            let options = {
                method: 'post',
                body: output,
                json: true,
                url: arrFreshdeskCustom[key]['domain'] + "api/v2/tickets",
                rejectUnauthorized: false,
                headers: {
                    "Authorization": "Basic " + arrFreshdeskCustom[key]['apikey'],
                    "Content-Type": "application/json"
                }
            }
            console.log(output);
            requestpost(options, function (err, res, body) {
                if (err) {
                    console.log('ERROR CREATE TICKET ---->', params.value.extension, err);
                } else {
                    let responseData = JSON.parse(JSON.stringify(body));
                    if (responseData.hasOwnProperty('errors')) {
                        console.log('CREATE TICKET ERROR');
                        console.log(responseData);
                    } else {
                        console.log('CREATE TICKET SUCCESS: TICKET ID ', body['id']);
                        console.log(responseData);
                        arrCalling[params.value.callrefid]['ticketId'] = body['id'];
                        console.log({ status: 'success', message: 'Phiếu #' + body['id'] + ' vừa được tạo bởi CTI' }, 'messageBox' + user_id);
                        emitData(listAgentConnect[key], encodeDataToClient({ status: 'success', message: 'Ticket #' + body['id'] + ' was just created by CTI' }), 'messageBox' + index.user_id);
                        emitData(listAgentConnect[key], encodeDataToClient({ status: 'success', message: body['id'] }), 'ticketBox' + user_id);
                    }

                }
            });

        }
    });
}

function updateTicketCustom(params) {
    let key = params.value.extension + '-' + params.value.connector_server;
    let requestpost = require('@cypress/request'),
        ticketId = arrCalling[params.value.callrefid]['ticketId'],
        subject = "<div><p>" + "<h4><u>Call details</u></h4>" + "<b>Caller</b> : " + params.value.fromnumber + "<br/>" + "<b>Called</b> : " + params.value.tonumber;
    let splitDate = params.value.starttime.split(' ');
    let splitTime = splitDate[1].split(':');
    let splitDate2 = splitDate[0].split('-');
    if (typeof params.value.starttime != 'undefined') {
        subject += "<br/>" + "<b>Start time</b> : " + params.value.starttime;
    }
    if (typeof params.value.answertime != 'undefined') {
        subject += "<br/>" + "<b>Answer time</b> : " + params.value.answertime;
    }
    if (typeof params.value.endtime != 'undefined') {
        subject += "<br/>" + "<b>End time</b> : " + params.value.endtime;
    }
    if (params.value.calltype == 'InboundExtension') {
        let qName = params.value.queue;
        if (qName != null && arrFreshdeskCustom[key]['queue_config'].hasOwnProperty(qName)) {
            subject += "<br/>" + "<b>Inbound queue</b> : " + arrFreshdeskCustom[key]['queue_config'][qName];
        } else {
            subject += "<br/>" + "<b>Inbound queue</b> : " + qName;
        }
        subject += "<br/>" + "<b>DID</b> : " + params.value.did;
    }
    subject += "<br/>" + "<b>Call status</b> : " + params.value.status + "<br/>" + "<b>Talk time</b> : " + params.value.billsec + " seconds<br/>" + "</p></div>";
    // if (params.value.status == "ANSWERED") {
    //   subject += "<div>" + "<h5>Recording</h5>" + "<audio controls='controls' id='file-record-call'><source src='" + params.value.recording_file + "' type='audio/wav'></audio></div>"
    // }
    setTimeout(() => {
        let output = {
            "description": subject,
            "status": 2,
            "priority": 1,
        };
        // if (params.value.freshdesk == 'freshdesk') {
        output['custom_fields'] = {
            // cf_original_date: splitDate2[0]+'-'+splitDate2[2]+'-'+splitDate2[1],
            // cf_original_date644195: splitDate[0],
            cf_hour: parseInt(splitTime[0]),
            cf_minute: parseInt(splitTime[1]),
            cf_second: parseInt(splitTime[2]),
            // cf_collaborator: arrFreshdeskCustom[key]['name'],
        };
        // }
        if (params.value.connector_server == 'voice_server_6') {
            // output['custom_fields']['cf_original_date'] = splitDate[0];
            delete output['custom_fields'];
        } else if (params.value.connector_server == 'voice_server_1') {
            output['custom_fields']['cf_original_date644195'] = splitDate[0];
            output['custom_fields']['cf_recording_url'] = params.value.recording_file;
        }
        // if(typeof params.value.hangupcause!='undefined'){
        //   if(params.value.hangupcause == 'COMPLETE_CALLER'){
        //     output['custom_fields']['cf_agent_handup'] = true;
        //   }else{
        //     output['custom_fields']['cf_agent_handup'] = false;
        //   }
        // }

        let options = {
            method: 'put',
            body: (output),
            json: true,
            url: arrFreshdeskCustom[key]['domain'] + "api/v2/tickets/" + ticketId,
            rejectUnauthorized: false,
            headers: {
                "Authorization": "Basic " + arrFreshdeskCustom[key]['apikey'],
                "Content-Type": "application/json",
            }
        }
        try {
            requestpost(options, function (err, res, body) {
                if (err) {
                    console.log('ERROR UPDATE TICKET ---->', params.value.extension, err);
                } else {
                    console.log(body);
                    console.log('UPDATE TICKET SUCCESS', arrCalling[params.value.callrefid]['ticketId']);
                    emitData(listAgentConnect[key], encodeDataToClient({ status: 'success', message: 'Ticket #' + arrCalling[params.value.callrefid]['ticketId'] + ' was just updated by CTI' }), 'messageBox' + output.user_id);
                    setTimeout(() => {
                        delete arrCalling[params.value.callrefid];
                        if (arrClick2call.hasOwnProperty(params.value.extension + '-' + params.value.tonumber)) delete arrClick2call[params.value.extension + '-' + params.value.tonumber];
                    }, 500)

                    if (typeof params.value.status != 'undefined' && ['ANSWERED', 'answer', 'answered'].indexOf(params.value.status) > -1) {
                        let bodyhtml = "<div>" + "<h5>Recording</h5>" + "<audio controls='controls' id='file-record-call'><source src='" + params.value.recording_file + "' type='audio/wav'></audio></div>";
                        let output2 = {
                            "body": bodyhtml,
                            "user_id": parseInt(arrFreshdeskCustom[key]['fd_adminid']),
                            "private": true,
                        };
                        let options = {
                            method: 'post',
                            body: (output2),
                            json: true,
                            url: arrFreshdeskCustom[key]['domain'] + "api/v2/tickets/" + ticketId + "/notes",
                            rejectUnauthorized: false,
                            headers: {
                                "Authorization": "Basic " + arrFreshdeskCustom[key]['apikey'],
                                "Content-Type": "application/json",
                            }
                        }
                        try {
                            requestpost(options, function (err, res, body) {
                                if (err) {
                                    console.log('ERROR ADD RECORDING TO TICKET ---->', params.value.extension, err);
                                } else {
                                    console.log(body);
                                    console.log('ADD RECORDING TO TICKET SUCCESS', ticketId);
                                }
                            });
                        } catch (err) {
                            console.log(err);
                        }
                    }
                }
            });
        } catch (err) {
            console.log(err);
        }
    }, 1000);
}

async function createTicketAbandon(params) {
    console.log(getTimeFormat(new Date()), '---------------------> EVENT ABANDON');
    console.log(JSON.stringify(params));
    console.log('_________________________________________________________');
    let key = params.value.queue + '-' + params.value.connector_server;
    var apiRequest = require('./request-promise');
    let phone = params.value.fromnumber;
    phone = phone.replace(/^(0|84)/, "+84");
    let splitDate = params.value.starttime.split(' ');
    let splitDate2 = splitDate[0].split('-');
    let splitTime = splitDate[1].split(':');
    let subject = `Abandoned Call - From ${phone} to queue ${params.value.queue}`;
    if (params.value.queue != null && arrFreshdeskCustom[key]['queue_config'].hasOwnProperty(params.value.queue)) {
        let queueName = arrFreshdeskCustom[key]['queue_config'][params.value.queue];
        subject = `Abandoned Call - From ${phone} to queue ${queueName}`;
    }
    let outputTicket = {
        subject: subject,
        status: 2,
        priority: 1,
        description: subject,
        name: '',
        phone: phone,
        tags: ['Incoming', 'Abandoned'],
        source: 3,
        group_id: parseInt(arrFreshdeskCustom[key]['fd_groupid']),
    };
    let description = "<div><p>" + "<h4><u>Call details</u></h4>" + "<b>Caller</b> : " + phone;
    if (typeof params.value.starttime != 'undefined') {
        description += "<br/>" + "<b>Start time</b> : " + params.value.starttime;
    }
    if (typeof params.value.endtime != 'undefined') {
        description += "<br/>" + "<b>End time</b> : " + params.value.endtime;
    }
    if (params.value.calltype == 'InboundExtension') {
        let qName = params.value.queue;
        // description += "<br/>" + "<b>Inbound queue</b> : " + qName + "<br/>" + "<b>DID</b> : " + params.value.did;
        if (qName != null && arrFreshdeskCustom[key]['queue_config'].hasOwnProperty(qName)) {
            description += "<br/>" + "<b>Inbound queue</b> : " + arrFreshdeskCustom[key]['queue_config'][qName];
        } else {
            description += "<br/>" + "<b>Inbound queue</b> : " + qName;
        }

        if (typeof params.value.did != 'undefined') {
            description += "<br/>" + "<b>DID</b> : " + params.value.did;
        }
    }
    description += "<br/>" + "<b>Call status</b> : " + params.event + "<br/>" + "<b>Wait time</b> : " + params.value.duration + " seconds<br/>";

    // outputTicket['type'] = 'Test System';
    // if (params.value.freshdesk == 'freshdesk') {
    outputTicket['custom_fields'] = {
        cf_record_type: 'Voice',
        // cf_original_date644195: splitDate[0],
        cf_hour: parseInt(splitTime[0]),
        cf_minute: parseInt(splitTime[1]),
        cf_second: parseInt(splitTime[2]),
    };
    if (params.value.duration < 5) {
        outputTicket['custom_fields']['cf_record_type'] = 'Soft Abandoned';
        outputTicket.tags = ['Incoming', 'Soft Abandoned'];
    } else {
        outputTicket['custom_fields']['cf_record_type'] = 'Abandoned';
        outputTicket.tags = ['Incoming', 'Abandoned'];
    }
    if (typeof params.value.ringnoanswer != 'undefined') {
        let ringnoanswer = [];
        if (params.value.ringnoanswer.length > 0) {
            params.value.ringnoanswer.forEach(e => {
                ringnoanswer.push(` ${e.extension} (${e.ringtime}s) `);
            });
            outputTicket['custom_fields']['cf_abandoned_type'] = 'Agent Did Not Pick Up';
            if (ringnoanswer.length > 0) {
                description += "<b>AgentRingNoAnswer</b> : " + ringnoanswer.join("->") + "<br/>";
            } else {
                description += "<b>AgentRingNoAnswer</b> : empty<br/>";
            }
        } else {
            outputTicket['custom_fields']['cf_abandoned_type'] = 'No Agent Available';
            description += "<b>AgentRingNoAnswer</b> : empty<br/>";
        }
    }
    // }
    if (params.value.connector_server == 'voice_server_6') {
        // outputTicket['custom_fields']['cf_original_date'] = splitDate[0];
        delete outputTicket['custom_fields'];
        delete outputTicket['group_id'];
    } else if (params.value.connector_server == 'voice_server_1') {
        // if (typeof outputTicket['custom_fields'] == 'undefined') {
        //     outputTicket['custom_fields'] = {};
        // }
        outputTicket['custom_fields']['cf_original_date644195'] = splitDate[0];
    }


    description += "</p></div>";
    outputTicket['description'] = description;

    if (typeof params.value.recording_file != 'undefined') {
        outputTicket.tags.push('Voicemail');
    }
    let options = {
        method: 'get',
        body: {
        },
        json: true,
        url: arrFreshdeskCustom[key]['domain'] + "api/v2/contacts?phone=" + encodeURIComponent(phone),
        rejectUnauthorized: false,
        headers: {
            "Authorization": "Basic " + arrFreshdeskCustom[key]['apikey'],
            "Content-Type": "application/json"
        }
    }
    console.log('==================>>>>>>> STEP 1: SEARCH CONTACT ', phone);
    let res_searchContact = [];
    try {
        res_searchContact = await apiRequest(options);
    } catch (e) {
        console.log('Error Search Contact', JSON.stringify(e));
    }
    if (res_searchContact.length == 0) {
        console.log('==================>>>>>>> STEP 2: SEARCH CONTACT EMPTY ---> CREATE NEW CONTACT ', phone);
        let options_createContact = JSON.parse(JSON.stringify(options));
        options_createContact.method = 'post';
        options_createContact.url = arrFreshdeskCustom[key]['domain'] + "api/v2/contacts";
        options_createContact.body = {
            name: phone,
            phone: phone,
            mobile: phone,
        }
        try {
            let res_createContact = await apiRequest(options_createContact);
            console.log('CREATE CONTACT SUCCESS ----->', phone);
            console.log(JSON.stringify(res_createContact));
            console.log('___________________________________________________________________');
            outputTicket['name'] = res_createContact.first_name;
            outputTicket['requester_id'] = res_createContact.id;
        } catch (e2) {
            console.log('Error Create Contact', JSON.stringify(e2));
        }
    } else {
        console.log('==================>>>>>>> STEP 2: EXISTED CONTACT ---> SKIP CREATE CONTACT ', phone);
        // console.log(res_searchContact);
        outputTicket['name'] = res_searchContact[0].first_name;
        outputTicket['requester_id'] = res_searchContact[0].id;
    }
    console.log('==================>>>>>>> STEP 3: CREATE TICKET', outputTicket);
    try {
        let options_createTicket = JSON.parse(JSON.stringify(options));
        options_createTicket.method = 'post';
        options_createTicket.url = arrFreshdeskCustom[key]['domain'] + "api/v2/tickets";
        options_createTicket.body = outputTicket;
        let res_createTicket = await apiRequest(options_createTicket);
        console.log('CREATE ABANDON TICKET SUCCESS ----->', res_createTicket.id, res_createTicket.subject);
        console.log(JSON.stringify(res_createTicket));
        console.log('___________________________________________________________________');
        if (typeof params.value.recording_file != 'undefined') {
            console.log('==================>>>>>>> STEP 4: IS VOICEMAIL ----> ADD RECORDING INTO TICKET');
            let bodyhtml = "<div>" + "<h5>Recording</h5>" + "<audio controls='controls' id='file-record-call'><source src='" + params.value.recording_file + "' type='audio/wav'></audio></div>";
            let output2 = {
                "body": bodyhtml,
                "user_id": parseInt(arrFreshdeskCustom[key]['fd_adminid']),
                "private": true,
            };
            let options_updateTicket = JSON.parse(JSON.stringify(options));
            options_updateTicket.method = 'post';
            options_updateTicket.url = arrFreshdeskCustom[key]['domain'] + "api/v2/tickets/" + res_createTicket.id + "/notes",
                options_updateTicket.body = output2;
            try {
                let res_updateTicket = await apiRequest(options_updateTicket);
                console.log('ADD VOICE MAIL RECORDING TO TICKET SUCCESS', res_createTicket.id);
                console.log(JSON.stringify(res_updateTicket));
            } catch (e4) {
                console.log('ERROR ADD VOICE MAIL RECORDING TO TICKET ---->', JSON.stringify(e4));
            }
        }
    } catch (e3) {
        console.log('Error Create Ticket', JSON.stringify(e3));
    }
    // requestpost(options, function (err, res, body) {
    //   if (err) {
    //     console.log('ERROR SEARCH CONTACT ---->', phone, err);
    //   } else {
    //     let contactName = null;
    //     let contactId = null;
    //     console.log('REQUEST SEARCH CONTACT SUCCESS', body);
    //     if (typeof body != 'undefined' && body != null && body.length > 0) {
    //       let data = body[0];
    //       contactName = data.name;
    //       contactId = data.id;
    //       console.log('RESPONSE SEARCH CONTACT ---->', data.name, phone);
    //     } else {
    //       console.log('RESPONSE SEARCH CONTACT ----> NULL', phone, body);
    //     }
    //     if (arrCalling.hasOwnProperty(params.value.callrefid)) {
    //       arrCalling[params.value.callrefid].contactId = contactId;
    //       arrCalling[params.value.callrefid].contactName = contactName;
    //       params.value.contactName = contactName;
    //       emitData(listAgentConnect[key], encodeDataToClient(params), 'ringing2');
    //     }
    //   }
    // });
}

async function createTicketOutboudMissCall(params) {
    let key = params.value.extension + '-' + params.value.connector_server;
    var apiRequest = require('./request-promise');
    let phone = params.value.tonumber;
    phone = phone.replace(/^(0|84)/, "+84");
    let splitDate = params.value.starttime.split(' ');
    let splitDate2 = splitDate[0].split('-');
    let splitTime = splitDate[1].split(':');
    let outputTicket = {
        subject: '',
        status: 5,
        priority: 1,
        description: '',
        name: '',
        phone: phone,
        tags: ['Outgoing', 'No Answer'],
        source: 3,
        group_id: parseInt(arrFreshdeskCustom[key]['fd_groupid']),
    };
    let description = "<div><p>" + "<h4><u>Call details</u></h4>" + "<b>Caller</b> : " + params.value.fromnumber;
    if (typeof params.value.starttime != 'undefined') {
        description += "<br/>" + "<b>Start time</b> : " + params.value.starttime;
    }
    if (typeof params.value.endtime != 'undefined') {
        description += "<br/>" + "<b>End time</b> : " + params.value.endtime;
    }
    if (params.value.calltype == 'InboundExtension') {
        let qName = params.value.queue;
        // description += "<br/>" + "<b>Inbound queue</b> : " + qName + "<br/>" + "<b>DID</b> : " + params.value.did;
        description += "<br/>" + "<b>Inbound queue</b> : " + qName;
    }
    if (typeof params.value.did != 'undefined') {
        description += "<br/>" + "<b>DID</b> : " + params.value.did;
    }
    description += "<br/>" + "<b>Call status</b> : " + params.value.status + "<br/>" + "<b>Wait time</b> : " + params.value.duration + " seconds<br/>" + "</p></div>";
    outputTicket['description'] = description;
    // outputTicket['type'] = 'No Answer';
    if (params.value.freshdesk == 'freshdesk') {
        outputTicket['custom_fields'] = {
            cf_record_type: 'No Answer',
            // cf_original_date644195: splitDate[0],
            cf_hour: parseInt(splitTime[0]),
            cf_minute: parseInt(splitTime[1]),
            cf_second: parseInt(splitTime[2]),

        };
    }
    if (params.value.connector_server == 'voice_server_6') {
        // outputTicket['custom_fields']['cf_original_date'] = splitDate[0];
        delete outputTicket['custom_fields'];
    } else if (params.value.connector_server == 'voice_server_1') {
        outputTicket['custom_fields']['cf_original_date644195'] = splitDate[0];
        // outputTicket['custom_fields']['cf_collaborator'] = arrFreshdeskCustom[key]['name'];
    }
    let options = {
        method: 'get',
        body: {
        },
        json: true,
        url: arrFreshdeskCustom[key]['domain'] + "api/v2/contacts?phone=" + encodeURIComponent(phone),
        rejectUnauthorized: false,
        headers: {
            "Authorization": "Basic " + arrFreshdeskCustom[key]['apikey'],
            "Content-Type": "application/json"
        }
    }
    console.log('==================>>>>>>> STEP 1: SEARCH CONTACT ', phone);
    let res_searchContact = [];
    try {
        res_searchContact = await apiRequest(options);
    } catch (e) {
        console.log('Error Search Contact', JSON.stringify(e));
    }
    if (res_searchContact.length == 0) {
        console.log('==================>>>>>>> STEP 2: SEARCH CONTACT EMPTY ---> CREATE NEW CONTACT ', phone);
        let options_createContact = JSON.parse(JSON.stringify(options));
        options_createContact.method = 'post';
        options_createContact.url = arrFreshdeskCustom[key]['domain'] + "api/v2/contacts";
        options_createContact.body = {
            name: phone,
            phone: phone,
            mobile: phone,
        }
        try {
            let res_createContact = await apiRequest(options_createContact);
            console.log('CREATE CONTACT SUCCESS ----->', phone);
            console.log(JSON.stringify(res_createContact));
            console.log('___________________________________________________________________');
            outputTicket['name'] = res_createContact.first_name;
            outputTicket['requester_id'] = res_createContact.id;
        } catch (e2) {
            console.log('Error Create Contact', JSON.stringify(e2));
        }
    } else {
        console.log('==================>>>>>>> STEP 2: EXISTED CONTACT ---> SKIP CREATE CONTACT ', phone);
        // console.log(res_searchContact);
        outputTicket['name'] = res_searchContact[0].first_name;
        outputTicket['requester_id'] = res_searchContact[0].id;
    }
    console.log('==================>>>>>>> STEP 3: CREATE TICKET', outputTicket);
    try {
        outputTicket['subject'] = `Outbound Call - From ${params.value.extension} to ${outputTicket['name']}`;
        // if(params.value.calltype == 'OutboundExtension'){
        //   outputTicket['subject'] = `Outbound Call - From ${params.value.extension} to ${outputTicket['name']}`;
        // }else{
        //   outputTicket['subject'] = `Inbound Call - From ${outputTicket['name']} to ${params.value.extension}`;
        // }

        let options_createTicket = JSON.parse(JSON.stringify(options));
        options_createTicket.method = 'post';
        options_createTicket.url = arrFreshdeskCustom[key]['domain'] + "api/v2/tickets";
        options_createTicket.body = outputTicket;
        let res_createTicket = await apiRequest(options_createTicket);
        console.log('CREATE OUTBOUND MISSCALL TICKET SUCCESS ----->', res_createTicket.id, res_createTicket.subject);
        console.log(JSON.stringify(res_createTicket));
        console.log('___________________________________________________________________');
    } catch (e3) {
        console.log('Error Create Ticket', JSON.stringify(e3));
    }
    // requestpost(options, function (err, res, body) {
    //   if (err) {
    //     console.log('ERROR SEARCH CONTACT ---->', phone, err);
    //   } else {
    //     let contactName = null;
    //     let contactId = null;
    //     console.log('REQUEST SEARCH CONTACT SUCCESS', body);
    //     if (typeof body != 'undefined' && body != null && body.length > 0) {
    //       let data = body[0];
    //       contactName = data.name;
    //       contactId = data.id;
    //       console.log('RESPONSE SEARCH CONTACT ---->', data.name, phone);
    //     } else {
    //       console.log('RESPONSE SEARCH CONTACT ----> NULL', phone, body);
    //     }
    //     if (arrCalling.hasOwnProperty(params.value.callrefid)) {
    //       arrCalling[params.value.callrefid].contactId = contactId;
    //       arrCalling[params.value.callrefid].contactName = contactName;
    //       params.value.contactName = contactName;
    //       emitData(listAgentConnect[key], encodeDataToClient(params), 'ringing2');
    //     }
    //   }
    // });
}
