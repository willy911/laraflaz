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
    // $(".dropify").dropify({
    //     messages: {
    //         default: "Seret atau jatuhkan file disini atau klik",
    //         replace: "Seret atau jatuhkan atau klik untuk menggantikan",
    //         remove: 'Hapus',
    //         error: "Ooops, terjadi kesalahan."
    //     },
    //     error: {
    //         fileSize: "Ukuran File terlalu besar (Maksimal 10MB)."
    //     }
    // });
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
                $(document).find('input').removeClass('is-invalid');
                $(document).find('select').removeClass('is-invalid');
                $(document).find('textarea').removeClass('is-invalid');
                $(document).find('b.text-danger').text('');
                
            },
            success: function(data) {
                reset_button(1);
                if (data.result == false) {
                    if (data.type == 'form-validation') {
                        $.each(data.msg, function(key, val) {
                            $("input[name=" + key + "]").addClass('is-invalid').focus();
                            $("select[name=" + key + "]").addClass('is-invalid').focus();
                            $("textarea[name=" + key + "]").addClass('is-invalid').focus();
                            $('b.' + key +'-invalid').html(val)
                        });
                    }
                    if (data.type == 'alert') {
                        swal.fire("Gagal!", data.msg, "error");
                    }
                } else {
                    reset_button(1);
                    $("#modal-form").modal('hide');
                    if (!data.redirect_url) {
                        swal.fire("Berhasil!", data.msg, "success")
                    } else {
                        swal.fire("Berhasil!", data.msg, "success").then(function() {
                            window.location = data.redirect_url;
                        });
                    }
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
function modal(type, title = 'Data', url) {
    if (type == 'add') {
        $('#modal-title').html('<i class="fa fa-plus-square"></i> Tambah ' + title );
    } else if (type == 'send') {
        $('#modal-title').html('<i class="fa fa-plus-square"></i> Kirim ' + title );
    } else if (type == 'edit') {
        $('#modal-title').html('<i class="fa fa-edit"></i> Edit ' + title );
    } else if (type == 'reply') {
        $('#modal-title').html('<i class="fa fa-edit"></i> Balas ' + title );
    } else if (type == 'delete') {
        $('#modal-title').html('<i class="fa fa-trash"></i> Delete ' + title );
    } else if (type == 'detail') {
        $('#modal-title').html('<i class="fa fa-search"></i> Detail ' + title );
    } else if (type == 'filter') {
        $('#modal-title').html('<i class="fa fa-filter"></i> Filter ' + title );
    } else if (type == 'confirm') {
        $('#modal-title').html('<i class="fa fa-check"></i> Confirm ' + title );
    } else {
        $('#modal-title').html('Empty');
    }
    if (type == 'add' || type == 'edit' || type == 'reply' || type == 'send') {
        $('#modal-footer').addClass('hidden');
    } else {
        $('#modal-footer').removeClass('hidden');
    }
    $.ajax({
        type: "GET",
        url: url,
        beforeSend: function() {
            swal.fire({
                title: 'Mohon tunggu...',
                didOpen: function () {
                  swal.showLoading()
                }
            })
            $('#modal-detail-body').html('<div class="text-center"><div class="loader-box"><div class="loader-3"></div></div></div>');
        },
        success: function(result) {
            $('#modal-form').modal({backdrop: 'static', keyboard: false});
            $('#modal-form').modal('show');
            $('#modal-detail-body').html(result);
            swal.close();
        },
        error: function() {
            $('#modal-form').modal('hide');
            swal.fire("Gagal!", "Terjadi kesalahan.", "error");
        }
    });
    $('#modal-detail').modal();
}
$('.select2').select2();
function copy(id) {
    var copyText = document.getElementById(id);
    copyText.select();
    copyText.setSelectionRange(0, 99999); /* For mobile devices */
    document.execCommand("copy");
    swal.fire("Disalin!", "'" + copyText.value + "'.", "success");
}