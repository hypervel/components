#!/bin/sh
set -eu

create_user() {
    username="$1"
    password="$2"
    sudo_access="$3"
    shift 3

    if ! id "$username" >/dev/null 2>&1; then
        adduser -D -s /bin/bash "$username"
    fi

    echo "$username:$password" | chpasswd

    home_directory="/home/$username"
    install -d -m 700 -o "$username" -g "$username" "$home_directory/.ssh"
    install -m 600 -o "$username" -g "$username" /dev/null "$home_directory/.ssh/authorized_keys"

    for public_key in "$@"; do
        cat "/usr/local/share/ssh/client-keys/$public_key" >> "$home_directory/.ssh/authorized_keys"
    done

    sudoers_file="/etc/sudoers.d/ssh-server-$username"

    if [ "$sudo_access" = "password" ]; then
        # Require every integration-test sudo command to authenticate independently.
        printf 'Defaults:%s timestamp_timeout=0\n%s ALL=(ALL:ALL) ALL\n' \
            "$username" "$username" > "$sudoers_file"
        chmod 440 "$sudoers_file"
    else
        rm -f "$sudoers_file"
    fi
}

install_host_key() {
    source="/usr/local/share/ssh/host-keys/ssh_server_$SSH_SERVER_IDENTITY"

    if [ ! -f "$source" ] || [ ! -f "$source.pub" ]; then
        echo "Unknown SSH server identity [$SSH_SERVER_IDENTITY]." >&2
        exit 1
    fi

    install -m 600 -o root -g root "$source" /etc/ssh/ssh_host_ed25519_key
    install -m 644 -o root -g root "$source.pub" /etc/ssh/ssh_host_ed25519_key.pub
}

: "${SSH_SERVER_IDENTITY:=a}"
: "${SSH_USER_A_NAME:=ssh_test_a}"
: "${SSH_USER_A_PASSWORD:=password-a}"
: "${SSH_USER_B_NAME:=ssh_test_b}"
: "${SSH_USER_B_PASSWORD:=password-b}"

create_user "$SSH_USER_A_NAME" "$SSH_USER_A_PASSWORD" password \
    ssh_test_a.pub ssh_test_a_encrypted.pub ssh_test_a_rsa.pub ssh_test_a_ecdsa.pub
create_user "$SSH_USER_B_NAME" "$SSH_USER_B_PASSWORD" none ssh_test_b.pub
install_host_key

# Keep one generic, container-internal echo endpoint available for clients that
# need to verify bidirectional forwarding and backpressure against real sockets.
nc -lk -p 9000 -e cat &

exec /usr/sbin/sshd -D -e
