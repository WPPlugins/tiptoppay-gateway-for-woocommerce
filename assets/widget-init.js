window.onload = function () {
    const widget = new tiptop.Widget();
    widget.start(widget_data.data)
        .then(function (widgetResult) {
            window.location.replace(widget_data.return_url);
        })
        .catch(function (error) {
            window.location.replace(widget_data.cancel_return_url);
        })
}