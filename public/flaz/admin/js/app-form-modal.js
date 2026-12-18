function reset_button(value = 0) {
    if (value == 0) {
        $('button[type="submit"]').attr('disabled', 'true');
        $('button[type="submit"]').text('');
        $('button[type="submit"]').append('<span class=\"spinner-grow spinner-grow-sm mb-1\"></span> Mohon tunggu...');
        $('button[type="reset"]').hide();
    } else {
        $('button[type="submit"]').removeAttr('disabled');
        $('button[type="submit"]').removeAttr('span');
        $('button[type="submit"]').text('');
        $('button[type="submit"]').append('<i class=\"fa fa-check\"></i> Submit');
        $('button[type="reset"]').show();
    }
}
$(function() {
    $('.select2').select2();
    $("#main-form").on('submit', function(e) {
        e.preventDefault();
        $.ajax({
            url: $(this).attr('action'),
            method: $(this).attr('method'),
            data: new FormData(this),
            processData: false,
            dataType: 'json',
            contentType: false,
            beforeSend: function() {
                reset_button(0);
                $(document).find('b.text-danger').text('');
                $(document).find('input').removeClass('is-invalid');
                $(document).find('select').removeClass('is-invalid');
                $(document).find('textarea').removeClass('is-invalid');
            },
            success: function(data) {
                reset_button(1);
                if (data.result == false) {
                    if (data.type == 'form-validation') {
                        $.each(data.msg, function(key, val) {
                            $("input[name=" + key + "]").addClass('is-invalid').focus();
                            $("select[name=" + key + "]").addClass('is-invalid').focus();
                            $("textarea[name=" + key + "]").addClass('is-invalid').focus();
                            $('b.' + key +'-invalid').html(val);
                        });
                    }
                    if (data.type == 'alert') {
                        swal.fire("Gagal!", data.msg, "error");
                    }
                } else {
                    reset_button(1);
                    $("#modal-service").modal('hide');
                    swal.fire("Berhasil!", data.msg, "success");
                }
            },
            error:function() {
                reset_button(1);
                $(document).find('b.text-danger').text('');
                $(document).find('input').removeClass('is-invalid');
                $(document).find('select').removeClass('is-invalid');
                $(document).find('textarea').removeClass('is-invalid');
                swal.fire("Gagal!", "Terjadi kesalahan.", "error");
            },
        });
    });
});
