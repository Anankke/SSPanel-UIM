// The node form: what each type needs to say, and the custom_config a new node of it starts with.
const nodeTypes = {
    1: {
        note: 'method 填 aes-128-gcm、aes-256-gcm 或 chacha20-ietf-poly1305；填 2022-blake3-aes-128-gcm、2022-blake3-aes-256-gcm 时要另填 server_key',
        config: {
            offset_port_node: '8388',
            offset_port_user: '8388',
            method: 'aes-128-gcm',
        },
    },
    11: {
        note: 'VLESS 的 xhttp 需要 mihomo 1.19.22 或 Xray 24.10.31 以上，VLESS 加密需要 mihomo 1.19.13 或 Xray 25.9.5 以上，更旧的连不上这个节点',
    },
    15: {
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
                portHopping: {enabled: false, autoConfigureFirewall: false, ports: ''},
            },
        },
    },
    16: {
        note: '客户端需要 mihomo 1.19.3 或 sing-box 1.12 以上，更旧的会整份订阅加载失败；带 REALITY 的只有 sing-box 能用',
        config: {
            offset_port_node: '443',
            offset_port_user: '443',
            host: '',
            allow_insecure: false,
        },
    },
    17: {
        note: '只有 mihomo 1.19.0 以上的客户端能用，更旧的会整份订阅加载失败；Xboard-Node 上用户变动要重启节点才生效',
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
