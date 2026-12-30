// The node form: what each type needs to say, and the custom_config a new node of it starts with.
const nodeTypes = {
    1: {
        note: 'method 填 aes-128-gcm、aes-256-gcm 或 chacha20-ietf-poly1305；填 2022-blake3-aes-128-gcm、2022-blake3-aes-256-gcm 时，server_key 不填就在保存时自动生成',
        config: {
            offset_port_node: '8388',
            offset_port_user: '8388',
            method: 'aes-128-gcm',
        },
    },
    2: {
        note: '后端是 v2node 或 Xboard-Node 时，自定义配置里要写 "user_key": "uuid"，用户的口令就是他的 UUID',
    },
    11: {
        note: 'VLESS 的 xhttp 需要 mihomo 1.19.22 或 Xray 24.10.31 以上，VLESS 加密需要 mihomo 1.19.13 或 Xray 25.9.5 以上，更旧的连不上这个节点。REALITY 的 private_key 和 short_ids 不填就在保存时自动生成',
    },
    15: {
        note: '端口跳跃在 portHopping 的 ports 里填端口范围就开，例如 20000-30000；写着 "enabled": false 时不开，删掉这一项才开',
        config: {
            offset_port_node: '443',
            offset_port_user: '443',
            host: '',
            allow_insecure: false,
            hysteria2: {
                version: 2,
                udpIdleTimeout: 60,
                masquerade: {type: '404'},
                finalmask: {
                    udp: [],
                    quicParams: {congestion: 'bbr'},
                },
                portHopping: {autoConfigureFirewall: false, ports: ''},
            },
        },
    },
    16: {
        note: '客户端需要 mihomo 1.19.3、sing-box 1.12、Surge iOS 5.21 或 Mac 6.8 以上，更旧的订阅里没有这个节点；带 REALITY 的只有 sing-box、Quantumult X 和 Loon 能用',
        config: {
            offset_port_node: '443',
            offset_port_user: '443',
            host: '',
            allow_insecure: false,
        },
    },
    17: {
        note: '客户端需要 mihomo 1.19.0、Quantumult X 1.9.0 或 Loon 3.5.4 以上，更旧的订阅里没有这个节点；Quantumult X 和 Loon 只能用 transport 是 TCP 的；Xboard-Node 上用户变动要重启节点才生效',
        config: {
            offset_port_node: '443',
            offset_port_user: '443',
            transport: 'TCP',
            multiplexing: 'MULTIPLEXING_LOW',
            traffic_pattern: '',
        },
    },
};

function followNodeType(editor) {
    const sort = document.getElementById('sort');
    const note = document.getElementById('sort-note');

    function showNote() {
        const text = nodeTypes[sort.value]?.note ?? '';

        note.lastElementChild.textContent = text;
        note.style.display = text === '' ? 'none' : '';
    }

    sort.addEventListener('change', function () {
        const config = nodeTypes[sort.value]?.config;

        showNote();

        if (config && Object.keys(editor.get()).length === 0) {
            editor.set(config);
        }
    });
    showNote();
}
