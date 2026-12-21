<?php
if (!defined('ABSPATH')) exit;

/** Domain operations for manager-initiated inquiry state changes. */
final class Vela_Inquiry_Actions {

    /** Apply one supported manager action; request authorization stays in the controller. */
    public function apply($id, $action, $now = null) {
        global $wpdb;
        $id = (int) $id;
        if ($id < 1) return false;

        $table = $wpdb->prefix . 'vela_inquiries';
        if ($now === null) $now = current_time('mysql');
        switch ($action) {
            case 'retry':
                $wpdb->update($table, ['status'=>'pending','grade'=>'','error'=>'','updated_at'=>$now], ['id'=>$id]);
                Vela_Queue::schedule('vela_inquiry_analyze_once', [$id]);
                return true;
            case 'assign':
                $wpdb->update($table, ['grade'=>'valid','status'=>'analyzed','updated_at'=>$now], ['id'=>$id]);
                Vela_Inquiry_Mailer::assign_and_notify($id);
                return true;
            case 'reassign':
                $wpdb->update($table, ['assigned_mailbox_id'=>0,'assigned_email'=>'','assigned_remark'=>'','status'=>'analyzed','updated_at'=>$now], ['id'=>$id]);
                Vela_Inquiry_Mailer::assign_and_notify($id);
                return true;
            case 'spam':
                $wpdb->update($table, ['grade'=>'spam','status'=>'spam','updated_at'=>$now], ['id'=>$id]);
                return true;
            case 'review':
                $wpdb->update($table, ['grade'=>'review','status'=>'review','updated_at'=>$now], ['id'=>$id]);
                return true;
            case 'close':
                $wpdb->update($table, ['status'=>'closed','updated_at'=>$now], ['id'=>$id]);
                return true;
            case 'delete':
                $this->delete($id);
                return true;
            default:
                return false;
        }
    }

    /** Delete one inquiry and its exclusively owned resources using the existing CAS guard. */
    public function delete($id) {
        global $wpdb;
        $id = (int) $id;
        if (!$id) return;
        $row = $wpdb->get_row($wpdb->prepare("SELECT attachments FROM {$wpdb->prefix}vela_inquiries WHERE id = %d", $id), ARRAY_A);
        if (!$row) return;
        // Preserve attachments when deletion fails or a concurrent migration changed the row.
        $deleted = $wpdb->delete($wpdb->prefix . 'vela_inquiries', ['id'=>$id, 'attachments'=>$row['attachments']], ['%d','%s']);
        if (!$deleted) return;
        $files = json_decode((string) $row['attachments'], true);
        foreach ((array) $files as $file) {
            if (is_array($file)) Vela_Inquiry_Attachments::delete($file);
        }
        $wpdb->delete($wpdb->prefix . 'vela_background_checks', ['inquiry_id'=>$id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'vela_assignments', ['inquiry_id'=>$id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'vela_usage_metrics', ['inquiry_id'=>$id], ['%d']);
    }
}
