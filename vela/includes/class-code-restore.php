<?php
if (!defined('ABSPATH')) exit;

/** Same-site formal-code recovery. Editor pointers are deliberately never replaced. */
final class Vela_Code_Restore {
    const INDEX = 'vela_restore_index';
    const JOB = 'vela_restore_job_';
    const CHUNK = 'vela_restore_chunk_';
    const CHUNK_BYTES = 262144;
    const MAX_BACKUPS = 10;
    const MAX_JOBS = 200;
    const REVIEW_TTL = 900;

    private static function error($message) { return new WP_Error('code_restore', $message); }
    private static function id($value) { return is_string($value) && preg_match('/^[a-f0-9]{32}$/D', $value); }
    private static function fresh($key, $default=false) {
        wp_cache_delete($key, 'options'); wp_cache_delete('notoptions', 'options'); return get_option($key, $default);
    }
    private static function json($value) { return wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
    private static function fingerprint(array $archive) { return hash('sha256', self::json($archive['payload'])); }
    private static function valid_job($job) {
        if(!is_array($job)) return false;
        foreach(['id','before_head','archive_head','release'] as $key) if(!self::id($job[$key]??null)) return false;
        foreach(['archive_checksum','file_hash'] as $key) if(!is_string($job[$key]??null) || !preg_match('/^[a-f0-9]{64}$/D',$job[$key])) return false;
        return is_string($job['created_at']??null) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D',$job['created_at'])
            && is_int($job['user_id']??null) && $job['user_id']>0 && is_bool($job['backup_deleted']??null)
            && is_int($job['bytes']??null) && $job['bytes']>0 && $job['bytes']<=Vela_Code_Backup::MAX_BYTES
            && is_int($job['chunks']??null) && $job['chunks']===(int)ceil($job['bytes']/self::CHUNK_BYTES)
            && in_array($job['status']??null,['preparing','ready','committed','committed_warning','failed','uncertain'],true);
    }
    private static function seal(array $data) {
        global $wpdb;
        $value = ['user'=>get_current_user_id(),'site'=>hash('sha256',home_url('/') . '|' . $wpdb->options),'issued'=>time(),'data'=>$data];
        $encoded = rtrim(strtr(base64_encode(self::json($value)), '+/', '-_'), '=');
        return $encoded . '.' . hash_hmac('sha256', 'vela-code-restore|' . $encoded, wp_salt('auth'));
    }
    private static function open($token) {
        global $wpdb;
        if (!is_string($token) || strlen($token)>2048 || !preg_match('/^([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/D',$token,$parts)
            || !hash_equals(hash_hmac('sha256','vela-code-restore|'.$parts[1],wp_salt('auth')),$parts[2])) return false;
        $value = json_decode(base64_decode(strtr($parts[1],'-_','+/'),true),true,8);
        if (!is_array($value) || ($value['user']??0)!==get_current_user_id() || get_current_user_id()<1
            || ($value['site']??'')!==hash('sha256',home_url('/').'|'.$wpdb->options)
            || !is_int($value['issued']??null) || $value['issued']>time() || time()-$value['issued']>=self::REVIEW_TTL
            || !is_array($value['data']??null)) return false;
        return $value['data'];
    }

    /** No uploaded archive is staged on disk, in a transient or in options. */
    private static function inspect($json) {
        if (!Vela_Code_Backup::allowed()) return self::error('仅站点管理员可恢复正式代码。');
        $report = Vela_Code_Backup::preflight($json);
        if (is_wp_error($report)) return $report;
        if ($report['blockers']) return self::error(implode(' ', $report['blockers']));
        $source = Vela_Code_Backup::decode($json);
        if (is_wp_error($source)) return $source;
        $captured = Vela_Code_Backup::capture();
        if (is_wp_error($captured)) return self::error('无法建立恢复前备份：'.$captured->get_error_message());
        $current = Vela_Code_Backup::decode($captured['json']);
        if (is_wp_error($current)) return $current;
        $before = $current['payload']['records'][$current['payload']['head']];
        $target = $source['payload']['records'][$source['payload']['head']];
        $a=array_keys($before['refs']); $b=array_keys($target['refs']); sort($a); sort($b);
        if ($a!==$b) return self::error('受控恢复要求当前与备份的组内资源完全相同；不创建资源，也不覆盖额外资源。');
        $changed=[];
        foreach ($before['refs'] as $resource=>$ref) {
            if ($current['payload']['snapshots'][$ref]['data']!==$source['payload']['snapshots'][$target['refs'][$resource]]['data']) $changed[]=$resource;
        }
        if (!$changed) return self::error('正式代码已与备份一致，无须恢复；当前草稿保持。');
        if ($captured['records']>=Vela_Code_Backup::MAX_RECORDS) return self::error('恢复将超过 200 条完整发布链上限，已停止；请先安排运维归档。');
        return ['source'=>$source,'current'=>$current,'backup'=>$captured,'before'=>$before,'target'=>$target,'changed'=>$changed,'report'=>$report,
            'binding'=>['file'=>hash('sha256',$json),'state'=>self::fingerprint($current),'head'=>$before['id']]];
    }

    public static function review($json) {
        if (!Vela_Code_Backup::allowed()) return self::error('仅站点管理员可恢复正式代码。');
        return Vela_Code_Releases::with_write_lock(function()use($json){
            $review=self::inspect($json);
            if (!is_wp_error($review)) $review['ticket']=self::seal($review['binding']);
            return $review;
        });
    }

    public static function jobs() {
        if (!Vela_Code_Backup::allowed()) return self::error('仅站点管理员可查看恢复记录。');
        $ids=self::fresh(self::INDEX,[]);
        if (!is_array($ids) || count($ids)>self::MAX_JOBS || ($ids && array_keys($ids)!==range(0,count($ids)-1))) return self::error('恢复记录索引损坏或达到上限，请联系运维。');
        $jobs=[];
        foreach ($ids as $id) {
            if (!self::id($id)) return self::error('恢复记录索引格式无效。');
            $job=self::fresh(self::JOB.$id);
            if (!self::valid_job($job) || $job['id']!==$id) return self::error('恢复记录缺失或损坏，请联系运维。');
            $jobs[]=$job;
        }
        if(count(array_unique($ids))!==count($ids)) return self::error('恢复记录索引存在重复项。');
        return $jobs;
    }

    /** Snapshots that a retained pre-restore checkpoint may still need. */
    public static function referenced_snapshots() {
        $jobs=self::jobs();
        if (is_wp_error($jobs)) return $jobs;
        $refs=[];
        foreach ($jobs as $job) {
            if (!empty($job['backup_deleted'])) continue;
            $checkpoint=self::checkpoint($job['id']);
            if (is_wp_error($checkpoint)) continue;
            $archive=Vela_Code_Backup::decode($checkpoint['json']);
            if (is_wp_error($archive)) continue;
            foreach ($archive['payload']['records'] as $record) {
                foreach (array_merge(array_values($record['refs']), array_values($record['baselines'])) as $ref) {
                    if (is_string($ref) && $ref !== '') $refs[$ref]=true;
                }
            }
        }
        return $refs;
    }

    private static function put_job(array $job, array $change) {
        $next=array_merge($job,$change);
        return Vela_Code_Releases::compare_option(self::JOB.$job['id'],$job,$next) ? $next : false;
    }

    /** The checkpoint lives in private, non-autoload DB chunks, never uploads/. */
    public static function checkpoint($id) {
        if (!Vela_Code_Backup::allowed() || !self::id($id)) return self::error('无权读取或恢复记录无效。');
        return Vela_Code_Releases::with_write_lock(function()use($id){
            if (!Vela_Code_Releases::write_lock_held()) return self::error('代码数据库锁已失效，未读取恢复前备份。');
            $job=self::fresh(self::JOB.$id);
            if (!self::valid_job($job) || $job['id']!==$id || $job['backup_deleted']) return self::error('恢复前备份不可用或已移除。');
            $json='';
            for ($i=0;$i<$job['chunks'];$i++) {
                if (!Vela_Code_Releases::write_lock_held()) return self::error('代码数据库锁已失效，未完成读取恢复前备份。');
                $part=self::fresh(self::CHUNK.$id.'_'.$i);
                if (!is_string($part) || strlen($part)>self::CHUNK_BYTES) return self::error('恢复前备份分块缺失或损坏。');
                $json.=$part;
            }
            if (strlen($json)!==$job['bytes'] || !hash_equals($job['file_hash'],hash('sha256',$json))) return self::error('恢复前备份完整性校验失败。');
            $archive=Vela_Code_Backup::decode($json);
            if (is_wp_error($archive) || $archive['payload']['head']!==($job['before_head']??'')) return self::error('恢复前备份引用链校验失败。');
            return ['json'=>$json,'job'=>$job];
        });
    }

    private static function save_checkpoint(array $review, $release) {
        $jobs=self::jobs(); if(is_wp_error($jobs)) return $jobs;
        if(count($jobs)>=self::MAX_JOBS) return self::error('恢复操作记录达到 200 条上限，请先安排运维归档。');
        $retained=0; foreach($jobs as $job) if(empty($job['backup_deleted'])) $retained++;
        if($retained>=self::MAX_BACKUPS) return self::error('已保留 10 份恢复前备份，请先下载并明确移除旧备份后重试。');
        $id=str_replace('-','',wp_generate_uuid4()); $json=$review['backup']['json'];
        $job=['id'=>$id,'created_at'=>current_time('mysql'),'user_id'=>get_current_user_id(),'status'=>'preparing',
            'before_head'=>$review['before']['id'],'archive_head'=>$review['target']['id'],'archive_checksum'=>$review['source']['checksum'],
            'release'=>$release,'chunks'=>(int)ceil(strlen($json)/self::CHUNK_BYTES),'bytes'=>strlen($json),
            'file_hash'=>hash('sha256',$json),'backup_deleted'=>false];
        // A failed attempt is visible even when its checkpoint is incomplete.
        $ids=self::fresh(self::INDEX,false); $next=is_array($ids)?$ids:[]; $next[]=$id;
        if(!Vela_Code_Releases::compare_option(self::JOB.$id,false,$job,true)
            || !Vela_Code_Releases::compare_option(self::INDEX,$ids,$next,$ids===false)) return self::error('恢复记录写入失败，正式代码未切换。');
        foreach(str_split($json,self::CHUNK_BYTES) as $i=>$part) {
            if(!Vela_Code_Releases::compare_option(self::CHUNK.$id.'_'.$i,false,$part,true)) {
                self::put_job($job,['status'=>'failed','reason'=>'checkpoint_write']);
                return self::error('恢复前备份写入失败，正式代码未切换；请在恢复记录中核对。');
            }
        }
        $checked=self::checkpoint($id);
        if(is_wp_error($checked)) { self::put_job($job,['status'=>'failed','reason'=>'checkpoint_verify']); return $checked; }
        $ready=self::put_job($job,['status'=>'ready']);
        return $ready ?: self::error('恢复前备份状态无法确认，正式代码未切换。');
    }

    /** No destructive rollback of metadata: only one fenced formal head write. */
    public static function commit($json, $ticket, $ack=false) {
        if(!Vela_Code_Backup::allowed() || $ack!==true) return self::error('请由管理员核对差异并明确确认正式代码恢复。');
        $binding=self::open($ticket);
        if(!$binding) return self::error('恢复确认已失效，请重新上传并核对差异。');
        return Vela_Code_Releases::with_write_lock(function()use($json,$binding){
            $review=self::inspect($json); if(is_wp_error($review)) return $review;
            if($binding!==$review['binding']) return self::error('文件或目标正式版本 / 草稿已变化，请重新核对差异。');
            $id=str_replace('-','',wp_generate_uuid4()); $refs=$review['before']['refs'];
            foreach($review['target']['refs'] as $resource=>$ref) $refs[$resource]=$ref;
            $resources=[]; foreach($refs as $resource=>$ref) if($review['before']['refs'][$resource]!==$ref) $resources[]=$resource;
            $record=['schema'=>1,'id'=>$id,'parent'=>$review['before']['id'],'kind'=>'group','resources'=>$resources,
                'refs'=>$refs,'baselines'=>$review['before']['baselines'],'dependencies'=>$review['target']['dependencies'],
                'created_at'=>current_time('mysql'),'user_id'=>get_current_user_id()];
            $record['checksum']=hash('sha256',wp_json_encode($record));
            // Ensure the resulting active chain is still exportable before any staging.
            $future=$review['current']; $future['payload']['head']=$id; $future['payload']['records']=[$id=>$record]+$future['payload']['records'];
            foreach($refs as $ref) $future['payload']['snapshots'][$ref]=$review['source']['payload']['snapshots'][$ref];
            unset($future['checksum']); $future['checksum']=hash('sha256',self::json($future));
            $valid=Vela_Code_Backup::decode(self::json($future)); if(is_wp_error($valid)) return self::error('恢复后备份边界校验失败：'.$valid->get_error_message());
            $job=self::save_checkpoint($review,$id); if(is_wp_error($job)) return $job;
            try {
                foreach(array_unique(array_values($refs)) as $ref) {
                    $key=Vela_Code_Releases::PREFIX.'snapshot_'.$ref; $snapshot=$review['source']['payload']['snapshots'][$ref];
                    $existing=self::fresh($key);
                    if(($existing!==false && $existing!==$snapshot) || ($existing===false && !Vela_Code_Releases::compare_option($key,false,$snapshot,true))
                        || self::fresh($key)!==$snapshot) throw new RuntimeException('snapshot_stage');
                }
                $items=[]; foreach($refs as $resource=>$ref) $items[$resource]=['draft_ref'=>$ref];
                $validation=apply_filters('vela_site_release_validate',[],$items,$refs,Vela_Site_Releases::dependency_check($items));
                if(is_wp_error($validation)) throw new RuntimeException('extension_veto');
                $fresh=Vela_Code_Backup::capture();
                if(is_wp_error($fresh) || self::fingerprint(Vela_Code_Backup::decode($fresh['json']))!==$binding['state']) throw new RuntimeException('state_changed');
                $result=Vela_Site_Releases::restore_manifest($record,$binding['head']);
                if(is_wp_error($result)) throw new RuntimeException('head_switch');
                $status=!empty($result['notification_warning'])?'committed_warning':'committed';
                $stored=self::put_job($job,['status'=>$status]);
                return ['job'=>$job['id'],'release'=>$id,'before_head'=>$job['before_head'],'status'=>$status,'audit_warning'=>!$stored];
            } catch(Throwable $error) {
                $head=self::fresh(Vela_Site_Releases::HEAD_OPTION,'');
                // Never call a committed operation a failure, and never overwrite another writer.
                $committed=$head===$id; $status=$committed?'committed_warning':($head===$binding['head']?'failed':'uncertain');
                $known=['snapshot_stage','extension_veto','state_changed','head_switch'];
                $reason=in_array($error->getMessage(),$known,true)?$error->getMessage():'runtime';
                self::put_job($job,['status'=>$status,'reason'=>$reason]);
                if($committed) return ['job'=>$job['id'],'release'=>$id,'before_head'=>$job['before_head'],'status'=>$status,'audit_warning'=>true];
                return self::error($status==='failed'?'恢复未提交，正式代码保持；恢复前备份及失败记录已保留。':'提交结果未能确认，请核对当前 Release 和恢复记录，勿重复提交。');
            }
        });
    }

    public static function delete_checkpoint($id,$ack=false) {
        if(!Vela_Code_Backup::allowed() || !self::id($id) || $ack!==true) return self::error('请明确确认已另存备份后再移除。');
        return Vela_Code_Releases::with_write_lock(function()use($id){
            $job=self::fresh(self::JOB.$id);
            if(!self::valid_job($job) || $job['id']!==$id) return self::error('恢复记录无效。');
            for($i=0;$i<$job['chunks'];$i++) {
                if(!Vela_Code_Releases::write_lock_held()) return self::error('锁已丢失，请重新检查备份移除状态。');
                $key=self::CHUNK.$id.'_'.$i; $part=self::fresh($key);
                if($part!==false && (!is_string($part) || !Vela_Code_Releases::delete_option_locked($key,$part))) return self::error('备份移除未完成，可重新核对后重试。');
                if(self::fresh($key)!==false) return self::error('备份移除未完成，可重新核对后重试。');
            }
            return self::put_job($job,['backup_deleted'=>true]) ? true : self::error('备份移除状态写入失败，请刷新核对。');
        });
    }
}
