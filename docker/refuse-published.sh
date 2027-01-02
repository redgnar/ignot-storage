#!/bin/sh
# Ends with 0 only when the registry says that it does not have the image given as $1.
set -u

if answer=$(docker manifest inspect "$1" 2>&1); then
    echo "$1 is published already" >&2
    exit 1
fi

case $answer in
    *'manifest unknown'* | *'no such manifest'* | *'name unknown'*) echo "$1 is not published yet" ;;
    *)
        echo "It is not known whether $1 is published: $answer" >&2
        exit 1
        ;;
esac
