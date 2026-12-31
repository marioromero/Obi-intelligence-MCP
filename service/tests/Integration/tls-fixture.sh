#!/bin/sh
# Temporary runner-only fixture. The administrator connects over its private socket.
set -eu
umask 077
test "$GITHUB_ACTIONS" = true
openssl req -x509 -newkey rsa:2048 -nodes -keyout ca.key -out ca.pem -days 1 -subj /CN=Lab
openssl req -x509 -newkey rsa:2048 -nodes -keyout other.key -out other.pem -days 1 -subj /CN=Other
openssl req -newkey rsa:2048 -nodes -keyout server.key -out server.csr -subj "/CN=$3"
echo "subjectAltName=IP:$3" > ext
openssl x509 -req -in server.csr -CA ca.pem -CAkey ca.key -CAcreateserial -out server.pem -days 1 -extfile ext
docker run --detach --name "$1" --network host --user "$(id -u):$(id -g)" \
    --mount "type=bind,src=$PWD,dst=/fixture" --entrypoint sh mariadb:11.8 -ec '
    umask 077
    mariadb-install-db --no-defaults --datadir=/tmp/obi --skip-test-db --auth-root-authentication-method=normal >/dev/null
    exec mariadbd --no-defaults --datadir=/tmp/obi --socket=/fixture/db.sock --pid-file=/fixture/db.pid \
      --skip-name-resolve --local-infile=0 --bind-address=127.0.0.1 --port="$1" \
      --ssl-key=/fixture/server.key --ssl-cert=/fixture/server.pem --ssl-ca=/fixture/ca.pem
    ' sh "$2"
